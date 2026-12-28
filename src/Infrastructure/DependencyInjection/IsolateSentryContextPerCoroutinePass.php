<?php

declare(strict_types=1);

namespace App\Infrastructure\DependencyInjection;

use App\Infrastructure\Sentry\CoroutineRuntimeContextStorage;
use Sentry\SentryBundle\EventListener\RuntimeContextListener;
use Sentry\State\HubInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Registers the coroutine-local Sentry context storage as soon as the container creates the hub.
 *
 * The SDK requires the storage to be in place before the first context starts. SentryBundle starts
 * contexts in RuntimeContextListener, which depends on the hub, so the hub's configurator always runs
 * earlier. The bundle's own hub definition is extended rather than redefined, because redefining it
 * would drop the client binding (see SentryHubServiceWiringTest).
 */
final class IsolateSentryContextPerCoroutinePass implements CompilerPassInterface
{
    /**
     * @throws \Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException
     */
    #[\Override]
    public function process(ContainerBuilder $container): void
    {
        // SentryBundle is only registered in prod (config/bundles.php).
        if (!$container->hasDefinition(RuntimeContextListener::class)) {
            return;
        }

        $container
            ->getDefinition(HubInterface::class)
            ->setConfigurator([CoroutineRuntimeContextStorage::class, 'register']);
    }
}
