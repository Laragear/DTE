<?php

namespace Tests\Unit\Services;

use Illuminate\Support\Carbon;
use Laragear\Dte\Data\Token;
use Laragear\Dte\Enums\DteType;
use Laragear\Dte\Gateways\Exceptions\TokenInvalidException;
use Laragear\Dte\Gateways\SoapGateway;
use Laragear\Dte\Services\DteAuthenticityVerifier;
use Laragear\Dte\Support\TokenAuthenticator;
use Laragear\Rut\Rut;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;
use Throwable;

class DteAuthenticityVerifierTest extends TestCase
{
    protected function makeVerifier(): DteAuthenticityVerifier
    {
        return $this->app->make(DteAuthenticityVerifier::class);
    }

    protected function mockTokenAuth(): void
    {
        $token = new Token('fake-token', time() + 3600);

        $this->mock(TokenAuthenticator::class, static function (MockInterface $mock) use ($token): void {
            $mock->expects('token')->zeroOrMoreTimes()->andReturn($token);
            $mock->expects('retryWithFreshToken')->zeroOrMoreTimes()
                ->andReturnUsing(static fn(callable $request, Rut $issuer) => $request());
        });
    }

    protected function mockSoapQuery(string $response): void
    {
        $this->mock(SoapGateway::class, static function (MockInterface $mock) use ($response): void {
            $mock->expects('query')->zeroOrMoreTimes()->andReturn($response);
        });
    }

    /**
     * An answer as the SII manual of `QueryEstDte` shows it.
     */
    protected function answer(string $state): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><SII:RESPUESTA xmlns:SII="http://www.sii.cl/XMLSchema">'
            ."<SII:RESP_HDR><ESTADO>$state</ESTADO><GLOSA_ESTADO>Glosa</GLOSA_ESTADO>"
            .'<NUM_ATENCION>532 ( 2004/06/14 16:44:20)</NUM_ATENCION></SII:RESP_HDR></SII:RESPUESTA>';
    }

    protected function verify(): bool
    {
        return $this->makeVerifier()->verify(
            Rut::parse('60.803.000-K'),
            Rut::parse('76123456-0'),
            DteType::Invoice,
            1,
            Carbon::parse('2026-03-09'),
            1000,
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Happy paths
    |--------------------------------------------------------------------------
    */

    #[TestWith(['DOK'])]
    #[TestWith(['TMD'])]
    #[TestWith(['TMC'])]
    #[TestWith(['MMD'])]
    #[TestWith(['MMC'])]
    #[TestWith(['AND'])]
    #[TestWith(['ANC'])]
    public function test_returns_true_when_the_data_matches(string $state): void
    {
        $this->mockTokenAuth();
        $this->mockSoapQuery($this->answer($state));

        static::assertTrue($this->verify());
    }

    #[TestWith(['DNK'])]
    #[TestWith(['FAU'])]
    #[TestWith(['FNA'])]
    #[TestWith(['FAN'])]
    #[TestWith(['EMP'])]
    public function test_returns_false_when_sii_denies_the_document(string $state): void
    {
        $this->mockTokenAuth();
        $this->mockSoapQuery($this->answer($state));

        static::assertFalse($this->verify());
    }

    public function test_reads_the_state_in_any_namespace(): void
    {
        $this->mockTokenAuth();
        // The examples of the manual have both `sii.cl` and `ssi.cl`.
        $this->mockSoapQuery(str_replace('www.sii.cl', 'www.ssi.cl', $this->answer('DOK')));

        static::assertTrue($this->verify());
    }

    public function test_queries_the_document_as_the_receiver(): void
    {
        $this->mockTokenAuth();

        $this->mock(SoapGateway::class, function (MockInterface $mock): void {
            $mock->expects('query')->withArgs(static function (
                Token $token,
                string $service,
                string $action,
                array $arguments,
            ): bool {
                static::assertSame(['QueryEstDte', 'getEstDte'], [$service, $action]);
                static::assertSame([
                    'RutConsultante' => 76123456,
                    'DvConsultante' => '0',
                    'RutCompania' => 60803000,
                    'DvCompania' => 'K',
                    'RutReceptor' => 76123456,
                    'DvReceptor' => '0',
                    'TipoDte' => 33,
                    'FolioDte' => 1,
                    'FechaEmisionDte' => '09032026',
                    'MontoDte' => 1000,
                    'Token' => 'fake-token',
                ], $arguments);

                return true;
            })->andReturn($this->answer('DOK'));
        });

        static::assertTrue($this->verify());
    }

    /*
    |--------------------------------------------------------------------------
    | Sad paths
    |--------------------------------------------------------------------------
    */

    public function test_throws_when_sii_is_unreachable(): void
    {
        $this->mockTokenAuth();

        $this->mock(SoapGateway::class, static function (MockInterface $mock): void {
            $mock->expects('query')->andThrow(new RuntimeException('SII timeout'));
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('SII timeout');

        $this->verify();
    }

    public function test_throws_when_the_token_is_invalid(): void
    {
        $this->mockTokenAuth();
        $this->mockSoapQuery($this->answer('002'));

        $this->expectException(TokenInvalidException::class);

        $this->verify();
    }

    #[TestWith(['-1'])]
    #[TestWith([''])]
    #[TestWith(['XYZ'])]
    public function test_throws_when_the_state_is_not_a_verdict(string $state): void
    {
        $this->mockTokenAuth();
        $this->mockSoapQuery($this->answer($state));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs("SII did not tell if the document is authentic (state '$state').");

        $this->verify();
    }

    public function test_throws_when_the_answer_is_not_xml(): void
    {
        $this->mockTokenAuth();
        $this->mockSoapQuery('Transaccion Rechazada');

        $this->expectException(Throwable::class);

        $this->verify();
    }
}
