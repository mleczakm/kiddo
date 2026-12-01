<?php

declare(strict_types=1);

namespace App\Infrastructure\ImapEngine;

use App\Application\CommandHandler\IncomingNotificationMailQuery;
use DirectoryTree\ImapEngine\Exceptions\ImapConnectionException;
use DirectoryTree\ImapEngine\MailboxInterface;
use DirectoryTree\ImapEngine\MessageInterface;
use DirectoryTree\ImapEngine\MessageQuery;
use Psr\Log\LoggerInterface;

final readonly class AliorNotificationMailProvider implements IncomingNotificationMailQuery
{
    public function __construct(
        private MailboxInterface $mailbox,
        private LoggerInterface $logger,
        private string $mailboxUsername,
        #[\SensitiveParameter]
        private string $mailboxPassword,
    ) {}

    /**
     * @return iterable<MessageInterface>
     */
    #[\Override]
    public function __invoke(): iterable
    {
        if ($this->mailboxUsername === '' || $this->mailboxPassword === '') {
            $this->logger->info('Gmail IMAP skipped: mailbox credentials are not configured');

            return;
        }

        try {
            $this->mailbox->reconnect();

            $query = $this->mailbox->inbox()->messages();
            if (!$query instanceof MessageQuery) {
                throw new \UnexpectedValueException('Expected an IMAP query with server-side filters.');
            }

            $query->__call('from', ['powiadomienia@alior.pl']);
            $query->__call('unseen', []);
            yield from $query->withHeaders()->withBody()->get();
        } catch (ImapConnectionException $exception) {
            // Timed out / refused / dropped: Gmail hiccups like this happen and the next run
            // 30s later reconnects. Bank mail also arrives through the signed webhook, and the
            // admin payment panels show the last successful import, so a warning (which stays
            // out of Sentry) is enough here (Sentry WARSZTATOWNIA-D4).
            $this->logger->warning('Gmail IMAP connection failed', [
                'exception' => $exception,
            ]);
        } catch (\Throwable $exception) {
            // Deliberately doesn't restart the worker (previously called
            // CurrentWorkerRestarterInterface::restart(), i.e. $server->stop($server->worker_id)).
            // A one-off Gmail hiccup here is normal and self-heals on the next scheduled run 30s
            // later - reconnect() above always tears down and rebuilds the connection from
            // scratch regardless of prior state, so nothing needs a restart to recover. Explicitly
            // stopping the worker raced against Swoole's own process management (observed as
            // "Server::stop_async_worker(): failed to push WORKER_STOP message, Error: No such
            // process"), corrupting a task-worker slot: for hours afterward, roughly half of
            // every message the scheduler's master-process tick dispatched (measured via
            // "Sending message" vs "Received message" log counts) was silently dropped, eventually
            // exhausting file descriptors and OOM-killing the whole container. A brief, external,
            // self-recovering IMAP hiccup should never risk that.
            $this->logger->error('Gmail IMAP query failed', [
                'exception' => $exception,
            ]);
        }
    }
}
