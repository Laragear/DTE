<?php

namespace Laragear\Dte\Gateways;

use Laragear\Dte\Enums\ReclamoAction;
use Laragear\Dte\Environment\EnvironmentResolver;
use Laragear\Dte\Gateways\Exceptions\TokenInvalidException;
use Laragear\Dte\Models\SiiInboundDocument;
use Laragear\Dte\Support\SiiEndpoints;
use Laragear\Dte\Support\SoapRetry;
use Laragear\Dte\Support\TokenAuthenticator;
use RuntimeException;
use function sprintf;

class ReclamoWebserviceGateway
{
    /**
     * Create a new Reclamo Webservice Gateway instance.
     */
    public function __construct(
        protected TokenAuthenticator $authenticator,
        protected EnvironmentResolver $environment,
        protected SoapClientFactory $soapClientFactory,
    ) {
        //
    }

    /**
     * Commercially accept a vendor invoice (Aceptación Comercial).
     */
    public function accept(SiiInboundDocument $document): void
    {
        $this->claim($document, ReclamoAction::Accept, '');
    }

    /**
     * Reject a vendor invoice commercially (Reclamo al Contenido).
     */
    public function reject(SiiInboundDocument $document, string $reason = ''): void
    {
        $this->claim($document, ReclamoAction::Reject, $reason);
    }

    /**
     * Reject a vendor invoice for missing goods (Falta Total).
     */
    public function rejectGoods(SiiInboundDocument $document, string $reason = ''): void
    {
        $this->claim($document, ReclamoAction::RejectGoods, $reason);
    }

    /**
     * Reject a vendor invoice for partially missing goods (Falta Parcial).
     */
    public function rejectPartial(SiiInboundDocument $document, string $reason = ''): void
    {
        $this->claim($document, ReclamoAction::RejectPartial, $reason);
    }

    /**
     * Confirm receipt of goods or services (Acuse de Recibo de Mercaderías).
     */
    public function confirmGoodsReceipt(SiiInboundDocument $document, string $reason = ''): void
    {
        $this->claim($document, ReclamoAction::GoodsReceipt, $reason);
    }

    /**
     * Send a claim action against a vendor invoice at the SII.
     *
     * The SII operation has no reason parameter, so the public methods accept a reason but none is sent.
     */
    protected function claim(SiiInboundDocument $document, ReclamoAction $action, string $reason): void
    {
        unset($reason);

        $issuer = $document->receiver_rut;

        $this->authenticator->retryWithFreshToken(function () use ($document, $action, $issuer): void {
            $token = $this->authenticator->token($issuer);
            $baseUrl = $this->environment->resolve()->reclamoBaseUrl();

            if ($baseUrl === null) {
                return;
            }

            $wsdlUrl = $baseUrl.'?wsdl';

            $client = $this->soapClientFactory->createAuthenticatedClient($wsdlUrl, $token);

            // The service also expects the token as a cookie.
            $client->__setCookie(SiiEndpoints::TOKEN_COOKIE, $token->value);

            $result = SoapRetry::call(function () use ($client, $document, $action) {
                // The service is RPC style: parameters are positional, in this order.
                return $client->__soapCall('ingresarAceptacionReclamoDoc', [
                    (string) $document->issuer_rut->num,
                    $document->issuer_rut->vd,
                    (string) $document->document_type->value,
                    (string) $document->folio,
                    // The SII codes differ from the enum values for these two actions.
                    match ($action) {
                        ReclamoAction::RejectGoods => 'RFT',
                        ReclamoAction::GoodsReceipt => 'ERM',
                        default => $action->value,
                    },
                ]);
            });

            $status = (string) ($result->codResp ?? '-1');

            // SII signals an inactive/invalid token with 001/002/003: refresh and retry.
            if (TokenStatus::isNotValid($status)) {
                throw new TokenInvalidException('SII Reclamo WS rejected the authentication token.');
            }

            if ((int) $status !== 0) {
                throw new RuntimeException(sprintf(
                    'SII Reclamo WS returned non-zero status %d for document %s/%d.',
                    (int) $status,
                    $document->issuer_rut->formatBasic(),
                    $document->folio,
                ));
            }
        }, $issuer);
    }
}
