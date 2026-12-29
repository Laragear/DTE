<?php

namespace Laragear\Dte\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laragear\Dte\Data\Token;
use Laragear\Dte\Enums\DteType;
use Laragear\Dte\Gateways\Exceptions\TokenInvalidException;
use Laragear\Dte\Gateways\SoapGateway;
use Laragear\Dte\Gateways\TokenStatus;
use Laragear\Dte\Support\TokenAuthenticator;
use Laragear\Dte\Support\XmlDomFactory;
use Laragear\Rut\Rut;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

use function in_array;
use function trim;

class DteAuthenticityVerifier
{
    /**
     * States of a document whose data matches, even if a later note modifies or annuls it.
     *
     * @see https://www.sii.cl/servicios_online/docs/estado_dte.pdf
     */
    protected const array AUTHENTIC = ['DOK', 'TMD', 'TMC', 'MMD', 'MMC', 'AND', 'ANC'];

    /**
     * States of a document with other data, not received, not authorized or annulled.
     */
    protected const array NOT_AUTHENTIC = ['DNK', 'FAU', 'FNA', 'FAN', 'EMP'];

    /**
     * Create a new DTE Authenticity Verifier instance.
     */
    public function __construct(
        protected SoapGateway $soapGateway,
        protected XmlDomFactory $xml,
        protected TokenAuthenticator $authenticator,
        protected LoggerInterface $logger,
    ) {
        //
    }

    /**
     * Query the SII WS to verify if the DTE exists in their records with the same data.
     *
     * @throws Throwable When the SII gives no verdict, so an outage never makes a document a forgery.
     */
    public function verify(
        Rut $issuer,
        Rut $receiver,
        DteType $type,
        int $folio,
        Carbon $issuedOn,
        int $amountTotal,
    ): bool {
        try {
            return $this->authenticator->retryWithFreshToken(function () use (
                $issuer,
                $receiver,
                $type,
                $folio,
                $issuedOn,
                $amountTotal
            ): bool {
                $token = $this->authenticator->token($receiver);
                $xml = $this->querySii($token, $issuer, $receiver, $type, $folio, $issuedOn, $amountTotal);

                $this->throwIfTokenInvalid($xml);

                return $this->evaluateVerificationResponse($xml);
            }, $receiver);
        } catch (Throwable $e) {
            $this->logger->warning('SII authenticity verification failed: '.$e->getMessage(), [
                'issuer' => $issuer->toString(),
                'receiver' => $receiver->toString(),
                'type' => $type->value,
                'folio' => $folio,
            ]);

            throw $e;
        }
    }

    /**
     * Ask the SII for the document authenticity.
     */
    protected function querySii(
        Token $token,
        Rut $issuer,
        Rut $receiver,
        DteType $type,
        int $folio,
        Carbon $issuedOn,
        int $amountTotal,
    ): string {
        // The advanced query (`QueryEstDteAv`) is only for those who represent the issuer.
        return (string) $this->soapGateway->query($token, 'QueryEstDte', 'getEstDte', [
            'RutConsultante' => $receiver->num,
            'DvConsultante' => $receiver->vd,
            'RutCompania' => $issuer->num,
            'DvCompania' => $issuer->vd,
            'RutReceptor' => $receiver->num,
            'DvReceptor' => $receiver->vd,
            'TipoDte' => $type->value,
            'FolioDte' => $folio,
            'FechaEmisionDte' => $issuedOn->format('dmY'),
            'MontoDte' => $amountTotal,
            'Token' => $token->value,
        ]);
    }

    /**
     * Throw when SII reports the token as invalid.
     */
    protected function throwIfTokenInvalid(string $xml): void
    {
        if ($this->isTokenInvalidStatus($xml)) {
            throw new TokenInvalidException('SII SOAP token was invalidated (001/002/003).');
        }
    }

    /**
     * Read the verdict from the response of the SII.
     */
    protected function evaluateVerificationResponse(string $xml): bool
    {
        // The manual of the SII shows more than one namespace, so only the name counts.
        $nodes = $this->xml->simpleXml($xml)->xpath('//*[local-name() = "ESTADO"]') ?: [];
        $state = trim((string) ($nodes[0] ?? ''));

        return match (true) {
            in_array($state, static::AUTHENTIC, true) => true,
            in_array($state, static::NOT_AUTHENTIC, true) => false,
            default => throw new RuntimeException(
                "SII did not tell if the document is authentic (state '$state')."
            ),
        };
    }

    /**
     * Checks if the XML response indicates an invalid/expired SOAP token.
     */
    protected function isTokenInvalidStatus(string $xml): bool
    {
        // SII returns 001 (inactive), 002 (invalid) or 003 (invalid) for a
        // token that must be refreshed by re-authenticating.
        return Str::contains($xml, array_map(
            static fn(string $code) => '<ESTADO>'.$code.'</ESTADO>',
            TokenStatus::INVALID_CODES,
        ));
    }
}
