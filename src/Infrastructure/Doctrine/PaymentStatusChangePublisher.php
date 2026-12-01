<?php

declare(strict_types=1);

namespace App\Infrastructure\Doctrine;

use App\Application\Command\PublishPaymentStatus;
use App\Entity\Payment;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Announces payment status changes once they are visible to other connections.
 *
 * onFlush collects the payments whose status is being written; postFlush (after the flush's own
 * commit) dispatches PublishPaymentStatus with DispatchAfterCurrentBusStamp - so inside a command
 * handler, whose transaction is still open at postFlush, it is deferred until the bus has
 * committed; outside a bus it runs right away. A browser that re-fetches on the push therefore
 * sees the new status.
 *
 * Keyed by entity manager: under Swoole coroutines each coroutine flushes its own pooled one.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class PaymentStatusChangePublisher
{
    /** @var array<int, array<string, true>> */
    private array $pending = [];

    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {}

    public function onFlush(OnFlushEventArgs $args): void
    {
        $entityManager = $args->getObjectManager();
        $unitOfWork = $entityManager->getUnitOfWork();

        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            if (!$entity instanceof Payment) {
                continue;
            }

            if (\array_key_exists('status', $unitOfWork->getEntityChangeSet($entity))) {
                $this->pending[spl_object_id($entityManager)][(string) $entity->getId()] = true;
            }
        }
    }

    /** @throws \Symfony\Component\Messenger\Exception\ExceptionInterface */
    public function postFlush(PostFlushEventArgs $args): void
    {
        $key = spl_object_id($args->getObjectManager());
        $paymentIds = array_keys($this->pending[$key] ?? []);
        unset($this->pending[$key]);

        foreach ($paymentIds as $paymentId) {
            $this->messageBus->dispatch(
                new PublishPaymentStatus((string) $paymentId),
                [new DispatchAfterCurrentBusStamp()],
            );
        }
    }
}
