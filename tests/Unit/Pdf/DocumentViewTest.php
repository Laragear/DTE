<?php

namespace Tests\Unit\Pdf;

use Laragear\Dte\Enums\DteType;
use Laragear\Dte\Models\SiiDte;
use Tests\DatabaseTestCase;

class DocumentViewTest extends DatabaseTestCase
{
    public function test_renders_the_parties_and_lines_from_the_payload(): void
    {
        $dte = SiiDte::factory()->create(['document_type' => DteType::PurchaseInvoice]);

        $dte->payload()->create([
            'header_id_doc' => ['issued_on' => '2026-08-15'],
            'header_issuer' => ['name' => 'Issuer Company', 'activity' => 'Software'],
            'header_receiver' => ['name' => 'Receiver Company'],
            'detail_items' => ['items' => [
                ['name' => 'Widget', 'unit_price' => 1000, 'quantity' => 3, 'discount_amount' => 500],
            ]],
            'references' => ['items' => []],
        ]);

        $html = view('dte::pdf.document', ['dte' => $dte->fresh(), 'barcode' => '', 'cedible' => false])->render();

        static::assertStringContainsString('Issuer Company', $html);
        static::assertStringContainsString('Receiver Company', $html);
        static::assertStringContainsString('Widget', $html);
        static::assertStringContainsString('$2.500', $html);
        static::assertStringContainsString('FACTURA DE COMPRA ELECTRÓNICA', $html);
    }
}
