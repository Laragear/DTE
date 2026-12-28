<?php

namespace Laragear\Dte\Mailbox\Drivers;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Laragear\Dte\Contracts\MailboxDriver;
use Laragear\Dte\Data\InboundEmailData;
use Laragear\Dte\Mailbox\XmlExtractor;
use Laragear\Dte\Proxies\ImapProxy;
use RuntimeException;

/**
 * Fetches UNREAD DTE exchange emails via traditional IMAP protocol.
 */
class ImapDriver implements MailboxDriver
{
    protected const string INBOX = 'INBOX';

    protected const string SEEN_FLAG = '\\Seen';

    // The values of FT_UID and FT_PEEK from ext-imap, which may not be installed.
    protected const int FETCH_UID = 1;

    protected const int FETCH_UID_PEEK = 3;

    /**
     * Create a new IMAP Driver instance.
     */
    public function __construct(
        protected ConfigRepository $config,
        protected ImapProxy $imap,
        protected XmlExtractor $xmlExtractor,
    ) {
        //
    }

    /**
     * Returns all unread DTE interchange emails from the IMAP mailbox.
     *
     * @return iterable<int, InboundEmailData>
     */
    public function unread(): iterable
    {
        $connection = $this->connect();

        try {
            $uids = $this->imap->search($connection, 'UNSEEN', SE_UID) ?: [];

            foreach ($uids as $uid) {
                // headerinfo() only takes sequence numbers, not UIDs. FT_PEEK keeps the message unread.
                $header = $this->imap->headerinfo($connection, $this->imap->msgno($connection, (int) $uid));
                $mimeHeader = $this->imap->fetchheader($connection, (int) $uid, static::FETCH_UID);
                $body = $this->imap->body($connection, (int) $uid, static::FETCH_UID_PEEK);

                if ($header === false || $mimeHeader === false || $body === false) {
                    continue;
                }

                // By using "unknown", we can know if the header is invalid or not.
                $from = $header->from[0] ?? (object) ['mailbox' => 'unknown', 'host' => 'unknown.cl'];

                $xml = $this->xmlExtractor->extractFromRaw($mimeHeader.$body);

                yield new InboundEmailData(
                    messageId: trim($header->message_id ?? ''),
                    sender: $from ? $from->mailbox.'@'.$from->host : '',
                    subject: $header->subject ?? '',
                    xmlAttachment: $xml !== '' ? $xml : $this->xmlExtractor->extractFromString($body),
                );
            }
        } finally {
            $this->imap->close($connection);
        }
    }

    /**
     * Mark a previously fetched message as read in the IMAP mailbox.
     */
    public function markAsRead(InboundEmailData $email): void
    {
        // Without a Message-ID there is no way to tell which message it was.
        if ($email->messageId === '') {
            return;
        }

        $connection = $this->connect();

        try {
            // ext-imap has no HEADER criterion: narrow by TEXT, then compare the header. A quote would break the criteria.
            $criteria = str_contains($email->messageId, '"') ? 'UNSEEN' : 'UNSEEN TEXT "'.$email->messageId.'"';

            foreach ($this->imap->search($connection, $criteria, SE_UID) ?: [] as $uid) {
                $header = $this->imap->headerinfo($connection, $this->imap->msgno($connection, (int) $uid));

                if ($header !== false && trim($header->message_id ?? '') === $email->messageId) {
                    $this->imap->setflag_full($connection, (string) $uid, static::SEEN_FLAG, ST_UID);
                }
            }
        } finally {
            $this->imap->close($connection);
        }
    }

    /**
     * Open an authenticated IMAP connection using the configured credentials.
     *
     * The shape is an ext-imap resource before PHP 8.4 and a final
     * `IMAP\Connection` object afterwards, so it is kept opaque here.
     */
    protected function connect(): mixed
    {
        $config = $this->driverConfig();

        $mailbox = sprintf(
            '{%s:%d/%s}%s',
            $config['host'],
            $config['port'] ?? 993,
            $config['encryption'] ?? 'ssl',
            static::INBOX,
        );

        $connection = $this->imap->open($mailbox, $config['username'] ?? '', $config['password'] ?? '');

        if ($connection === false) {
            throw new RuntimeException('Could not connect to IMAP server: '.$this->imap->last_error());
        }

        return $connection;
    }

    /**
     * Return the IMAP driver configuration.
     *
     * @return array<string, mixed>
     */
    protected function driverConfig(): array
    {
        return $this->config->get('dte.mailbox.drivers.imap', []);
    }
}
