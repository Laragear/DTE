<?php

namespace Laragear\Dte\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\DateFactory;
use Laragear\Dte\Builders\Iecv\IecvPurchaseData;
use Laragear\Dte\Enums\DteStatus;
use Laragear\Dte\Enums\DteType;
use Laragear\Dte\Enums\IecvType;
use Laragear\Dte\Enums\InboundDteStatus;
use Laragear\Dte\Models\SiiDte;
use Laragear\Dte\Models\SiiInboundDocument;
use Laragear\Dte\Services\IecvService;
use Laragear\Rut\Rut;
use RuntimeException;
use SimpleXMLElement;

use function is_numeric;
use function mb_strtolower;
use function str_contains;

class SendIecvCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'dte:send-iecv
                            {--period= : Tax period in AAAA-MM format (defaults to last month)}
                            {--type=sales : Book operation, "sales" or "purchases"}
                            {--issuer= : RUT of the company filing the book}
                            {--sender= : RUT of the user sending the book (defaults to issuer)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Assemble an IECV book from a tax period, sign it, and send it to the SII';

    /**
     * Execute the console command.
     */
    public function handle(IecvService $service, DateFactory $date): int
    {
        $period = $this->option('period');
        $period = is_string($period) && $period !== ''
            ? $period
            : $date->now()->subMonth()->format('Y-m');

        $issuer = $this->rut('issuer') ?? SiiDte::query()->latest('id')->first()?->issuer_rut;

        if ($issuer === null) {
            $this->error('No issuer RUT could be resolved. Pass --issuer or store at least one DTE.');

            return self::FAILURE;
        }

        $sender = $this->rut('sender') ?? $issuer;
        $type = $this->bookType();
        $dtes = $this->documents($period, $issuer, $type);

        // A purchases book also files what suppliers sent to the company.
        $received = $type === IecvType::Purchases
            ? $this->receivedDocuments($period, $issuer)
            : new EloquentCollection();

        if ($dtes->isEmpty() && $received->isEmpty()) {
            $this->error("No documents found to file for period [{$period}].");

            return self::FAILURE;
        }

        $book = $type === IecvType::Sales
            ? $service->sendSales($issuer, $dtes, $period, senderRut: $sender)
            : $service->sendPurchases(
                $issuer,
                [...$this->purchaseEntries($dtes), ...$this->receivedEntries($received)],
                $period,
                senderRut: $sender,
            );

        $this->info(
            "Book [{$book->getKey()}] ({$book->type->value} {$book->period}) sent with Track ID: {$book->track_id}"
        );

        return self::SUCCESS;
    }

    /**
     * Resolve the book operation to file.
     */
    protected function bookType(): IecvType
    {
        $type = $this->option('type');

        return match (mb_strtolower(is_string($type) ? $type : '')) {
            'purchases',
            'purchase',
            'compra' => IecvType::Purchases,
            default => IecvType::Sales,
        };
    }

    /**
     * Parse an explicitly provided RUT option.
     */
    protected function rut(string $option): ?Rut
    {
        $value = $this->option($option);

        if (is_string($value) && (is_numeric($value) || str_contains($value, '-'))) {
            return Rut::parse($value);
        }

        return null;
    }

    /**
     * Retrieve the documents the issuer emitted in the period that belong in the book.
     *
     * @return EloquentCollection<int, SiiDte>
     */
    protected function documents(string $period, Rut $issuer, IecvType $type): EloquentCollection
    {
        // The books are eager-loaded so the service can assert no document was
        // already filed without querying each document relation separately.
        return SiiDte::query()
            ->with('iecv')
            ->where('issuer_num', $issuer->num)
            ->whereNotNull('folio')
            ->whereIn('status', [DteStatus::Accepted, DteStatus::Sent])
            ->whereBetween('issued_on', ["{$period}-01", "{$period}-31"])
            // The only emitted documents that are purchases are purchase invoices and their notes.
            ->when($type === IecvType::Purchases, static fn (Builder $query): Builder => $query->where(
                static function (Builder $query): void {
                    $query
                        ->where('document_type', DteType::PurchaseInvoice)
                        ->orWhere(static function (Builder $query): void {
                            $query
                                ->whereIn('document_type', [DteType::CreditNote, DteType::DebitNote])
                                ->whereHas('references', static function (Builder $query): void {
                                    $query->where('document_type', (string) DteType::PurchaseInvoice->value);
                                });
                        });
                },
            ))
            ->oldest('issued_on')
            ->get();
    }

    /**
     * Retrieve the supplier documents the issuer received in the period.
     *
     * @return EloquentCollection<int, SiiInboundDocument>
     */
    protected function receivedDocuments(string $period, Rut $issuer): EloquentCollection
    {
        return SiiInboundDocument::query()
            ->with('payload')
            ->where('receiver_num', $issuer->num)
            ->whereBetween('issued_on', ["{$period}-01", "{$period}-31"])
            // Receipts and dispatch guides are not filed in the books.
            ->whereNotIn('document_type', [DteType::Receipt, DteType::ExemptReceipt, DteType::DispatchGuide])
            ->whereNotIn('status', [
                InboundDteStatus::PhantomPending,
                InboundDteStatus::Forged,
                InboundDteStatus::TechnicalRejected,
                InboundDteStatus::CommercialRejected,
            ])
            ->oldest('issued_on')
            ->get();
    }

    /**
     * Map the emitted documents into purchase entries, filed under the supplier RUT.
     *
     * @param  Collection<int, SiiDte>  $dtes
     * @return array<int, IecvPurchaseData>
     */
    protected function purchaseEntries(Collection $dtes): array
    {
        return $dtes->map(static fn (SiiDte $dte): IecvPurchaseData => new IecvPurchaseData(
            $dte->document_type,
            // Only documents with a folio and issue date are collected, so both
            // are always set here.
            (int) $dte->folio,
            $dte->issued_on?->format('Y-m-d') ?? '',
            $dte->receiver_rut,
            $dte->amount_net,
            $dte->amount_exempt,
            $dte->iva_common_use,
        ))->all();
    }

    /**
     * Map the received documents into purchase entries, reading the amounts from their XML.
     *
     * @param  Collection<int, SiiInboundDocument>  $documents
     * @return array<int, IecvPurchaseData>
     */
    protected function receivedEntries(Collection $documents): array
    {
        return $documents->map(static function (SiiInboundDocument $document): IecvPurchaseData {
            $xml = $document->payload->xml
                ?? throw new RuntimeException(
                    "The received document [{$document->getKey()}] has no XML to take its amounts from."
                );

            $totals = (new SimpleXMLElement($xml))->Documento->Encabezado->Totales;

            return new IecvPurchaseData(
                $document->document_type,
                (int) $document->folio,
                $document->issued_on->format('Y-m-d'),
                $document->issuer_rut,
                (int) $totals->MntNeto,
                (int) $totals->MntExe,
            );
        })->all();
    }
}
