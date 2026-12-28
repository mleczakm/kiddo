<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\DependencyInjection;

use App\Infrastructure\DependencyInjection\IsolateSentryContextPerCoroutinePass;
use App\Infrastructure\Sentry\CoroutineRuntimeContextStorage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Sentry\SentryBundle\EventListener\RuntimeContextListener;
use Sentry\State\Hub;
use Sentry\State\HubInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

#[Group('unit')]
final class IsolateSentryContextPerCoroutinePassTest extends TestCase
{
    public function testItRegistersTheStorageWithoutReplacingTheBundlesHubDefinition(): void
    {
        $container = new ContainerBuilder();
        $container->register(RuntimeContextListener::class);
        $container->register(HubInterface::class, Hub::class)->addMethodCall('bindClient', ['client']);

        new IsolateSentryContextPerCoroutinePass()->process($container);

        $hub = $container->getDefinition(HubInterface::class);
        static::assertSame([CoroutineRuntimeContextStorage::class, 'register'], $hub->getConfigurator());
        static::assertTrue($hub->hasMethodCall('bindClient'));
    }

    public function testItIsANoOpWithoutSentryBundle(): void
    {
        $container = new ContainerBuilder();
        $container->register(HubInterface::class, Hub::class);

        new IsolateSentryContextPerCoroutinePass()->process($container);

        static::assertNull($container->getDefinition(HubInterface::class)->getConfigurator());
    }
}
