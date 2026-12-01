<?php

declare(strict_types=1);

namespace App\Infrastructure\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\ServicesResetterInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(event: 'kernel.terminate', method: 'onKernelTerminate')]
final class EntityManagerResetter implements ServicesResetterInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    #[\Override]
    public function reset(bool $shutdown = false): void
    {
        $this->entityManager->close();
    }

    public function onKernelTerminate(): void
    {
        $this->reset();
    }
}
