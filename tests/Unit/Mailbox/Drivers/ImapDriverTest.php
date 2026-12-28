<?php

namespace Tests\Unit\Mailbox\Drivers;

use const FT_UID;
use const SE_UID;

use Illuminate\Contracts\Mail\Mailer as MailerContract;
use Laragear\Dte\Data\InboundEmailData;
use Laragear\Dte\Mailbox\Drivers\ImapDriver;
use Laragear\Dte\Proxies\ImapProxy;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

/**
 * These constants are defined to avoid testing on PHP without IMAP.
 */
if (! defined('SE_UID')) {
    define('SE_UID', 1);
}
if (! defined('FT_UID')) {
    define('FT_UID', 1);
}
if (! defined('FT_PEEK')) {
    define('FT_PEEK', 2);
}
if (! defined('ST_UID')) {
    define('ST_UID', 1);
}
if (! defined('SE_FREE')) {
    define('SE_FREE', 2);
}
if (! defined('SE_NOPREFETCH')) {
    define('SE_NOPREFETCH', 4);
}

class ImapDriverTest extends TestCase
{
    /**
     * Build an opaque stand-in for the IMAP connection.
     *
     * `IMAP\Connection` is final since PHP 8.4, so Mockery cannot replace its
     * methods. The driver never dereferences the connection -- it only hands it
     * to the ImapProxy, which is mocked here -- so an untyped object is enough.
     */
    protected function fakeConnection(): object
    {
        return new class {};
    }

    protected function makeDriver(array $config = []): ImapDriver
    {
        $this->config('dte.mailbox.drivers.imap', array_merge([
            'host' => 'imap.example.com',
            'port' => 993,
            'encryption' => 'ssl',
            'username' => 'test@example.com',
            'password' => 'secret',
        ], $config));

        return $this->app->make(ImapDriver::class);
    }

    public function test_decodes_a_mime_attachment(): void
    {
        $connection = $this->fakeConnection();

        $header = "Content-Type: multipart/mixed; boundary=b\r\nMIME-Version: 1.0\r\n\r\n";
        $body = "--b\r\nContent-Type: application/xml\r\nContent-Disposition: attachment; filename=dte.xml\r\n"
            ."Content-Transfer-Encoding: base64\r\n\r\n"
            .base64_encode('<?xml version="1.0"?><EnvioDTE></EnvioDTE>')."\r\n--b--\r\n";

        $this->mock(ImapProxy::class, static function (MockInterface $mock) use ($connection, $header, $body): void {
            $mock->expects('open')->andReturn($connection);
            $mock->expects('search')->andReturn([10]);
            $mock->allows('msgno')->andReturn(1);
            $mock->allows('headerinfo')->andReturn((object) ['message_id' => 'msg-10']);
            $mock->allows('fetchheader')->andReturn($header);
            $mock->allows('body')->andReturn($body);
            $mock->expects('close');
        });

        $this->mock(MailerContract::class);

        $emails = iterator_to_array($this->makeDriver()->unread());

        static::assertSame('<?xml version="1.0"?><EnvioDTE></EnvioDTE>', $emails[0]->xmlAttachment);
    }

    public function test_yields_unread_emails_and_extracts_xml(): void
    {
        $connection = $this->fakeConnection();

        $this->mock(ImapProxy::class, static function (MockInterface $mock) use ($connection): void {
            $mock
                ->expects('open')
                ->with('{imap.example.com:993/ssl}INBOX', 'test@example.com', 'secret')
                ->andReturn($connection);

            $mock
                ->expects('search')
                ->with($connection, 'UNSEEN', SE_UID)
                ->andReturn([10, 11, 12]);

            // Sequence numbers differ from UIDs.
            foreach ([10 => 1, 11 => 2, 12 => 3] as $uid => $number) {
                $mock->expects('msgno')->with($connection, $uid)->andReturn($number);
                $mock->expects('fetchheader')->with($connection, $uid, FT_UID)->andReturn("Subject: x\r\n\r\n");
            }

            $mock
                ->expects('headerinfo')
                ->with($connection, 1)
                ->andReturn((object) [
                    'message_id' => 'msg-10',
                    'subject' => 'Factura 10',
                    'from' => [(object) ['mailbox' => 'sender', 'host' => 'domain.com']],
                ]);

            $mock
                ->expects('body')
                ->with($connection, 10, FT_UID | FT_PEEK)
                ->andReturn("Some text\n\n<?xml version=\"1.0\"?><EnvioDTE></EnvioDTE>");

            $mock
                ->expects('headerinfo')
                ->with($connection, 2)
                ->andReturn((object) [
                    'message_id' => 'msg-11',
                    'subject' => 'Factura 11',
                ]);

            $mock
                ->expects('body')
                ->with($connection, 11, FT_UID | FT_PEEK)
                ->andReturn("Some text\n\n".base64_encode('<?xml version="1.0"?><EnvioDTE></EnvioDTE>'));

            $mock->expects('headerinfo')->with($connection, 3)->andReturn(false);
            $mock->expects('body')->with($connection, 12, FT_UID | FT_PEEK)->andReturn(false);

            $mock->expects('close')->with($connection);
        });

        $this->mock(MailerContract::class);

        $driver = $this->makeDriver();

        $emails = iterator_to_array($driver->unread());

        static::assertCount(2, $emails);

        static::assertInstanceOf(InboundEmailData::class, $emails[0]);
        static::assertSame('msg-10', $emails[0]->messageId);
        static::assertSame('sender@domain.com', $emails[0]->sender);
        static::assertSame('Factura 10', $emails[0]->subject);
        static::assertStringContainsString('<?xml', $emails[0]->xmlAttachment);

        static::assertSame('msg-11', $emails[1]->messageId);
        static::assertSame('unknown@unknown.cl', $emails[1]->sender);
        static::assertSame('Factura 11', $emails[1]->subject);
        static::assertStringContainsString('<?xml', $emails[1]->xmlAttachment);
    }

    public function test_marks_as_read(): void
    {
        $connection = $this->fakeConnection();

        $this->mock(ImapProxy::class, static function (MockInterface $mock) use ($connection): void {
            $mock->expects('open')->andReturn($connection);

            $mock
                ->expects('search')
                ->with($connection, 'UNSEEN TEXT "<msg-10>"', SE_UID)
                ->andReturn([10, 11]);

            $mock->allows('msgno')->andReturnArg(1);
            // The second message only quotes the ID in its text.
            $mock->allows('headerinfo')->with($connection, 10)->andReturn((object) ['message_id' => ' <msg-10>']);
            $mock->allows('headerinfo')->with($connection, 11)->andReturn((object) ['message_id' => '<reply>']);

            $mock
                ->expects('setflag_full')
                ->with($connection, '10', '\\Seen', ST_UID);

            $mock->expects('close')->with($connection);
        });

        $this->mock(MailerContract::class);

        $driver = $this->makeDriver();

        $driver->markAsRead(new InboundEmailData('<msg-10>', '', '', ''));
    }

    public function test_marks_nothing_without_a_message_id(): void
    {
        $this->mock(ImapProxy::class, static function (MockInterface $mock): void {
            $mock->expects('open')->never();
            $mock->expects('setflag_full')->never();
        });

        $this->mock(MailerContract::class);

        $this->makeDriver()->markAsRead(new InboundEmailData('', '', '', ''));
    }

    public function test_throws_exception_on_connection_failure(): void
    {
        $this->mock(ImapProxy::class, static function (MockInterface $mock): void {
            $mock->expects('open')->andReturn(false);
            $mock->expects('last_error')->andReturn('Auth failed');
        });

        $this->mock(MailerContract::class);

        $driver = $this->makeDriver();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Could not connect to IMAP server: Auth failed');

        iterator_to_array($driver->unread());
    }

    public function test_returns_raw_body_if_xml_not_detected(): void
    {
        $connection = $this->fakeConnection();

        $this->mock(ImapProxy::class, static function (MockInterface $mock) use ($connection): void {
            $mock->expects('open')->andReturn($connection);

            $mock->expects('search')->andReturn([10, 11]);
            $mock->allows('msgno')->andReturnArg(1);
            $mock->allows('fetchheader')->andReturn("Subject: x\r\n\r\n");
            $mock->expects('close')->with($connection);

            $mock
                ->expects('headerinfo')
                ->with($connection, 10)
                ->andReturn((object) [
                    'message_id' => 'msg-10',
                    'subject' => 'Factura 10',
                    'from' => [(object) ['mailbox' => 'sender', 'host' => 'domain.com']],
                ]);

            $mock
                ->expects('body')
                ->with($connection, 10, FT_UID | FT_PEEK)
                ->andReturn('plain text email without xml');

            $mock
                ->expects('headerinfo')
                ->with($connection, 11)
                ->andReturn((object) [
                    'message_id' => 'msg-11',
                    'subject' => 'Factura 11',
                    'from' => [(object) ['mailbox' => 'sender', 'host' => 'domain.com']],
                ]);

            $mock
                ->expects('body')
                ->with($connection, 11, FT_UID | FT_PEEK)
                ->andReturn(base64_encode('plain text without xml tag'));
        });

        $this->mock(MailerContract::class);

        $driver = $this->makeDriver();
        $emails = iterator_to_array($driver->unread());

        static::assertSame('plain text email without xml', $emails[0]->xmlAttachment);
        static::assertSame(base64_encode('plain text without xml tag'), $emails[1]->xmlAttachment);
    }
}
