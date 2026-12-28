<?php

namespace Tests\Unit\Gateways;

use Laragear\Dte\Gateways\Exceptions\TokenInvalidException;
use Laragear\Dte\Gateways\UploadResponseParser;
use Tests\TestCase;

class UploadResponseParserTest extends TestCase
{
    public function test_unauthenticated_status_asks_for_a_new_token(): void
    {
        $this->expectException(TokenInvalidException::class);

        (new UploadResponseParser)->parseTrackId('<RECEPCIONDTE><STATUS>5</STATUS></RECEPCIONDTE>');
    }
}
