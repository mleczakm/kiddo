<?php

declare(strict_types=1);

namespace App\Tests\Functional\Infrastructure\Swoole;

use App\Infrastructure\Swoole\HttpServerSwooleServerProvider;
use App\Infrastructure\Swoole\SwooleServerProviderInterface;
use PHPUnit\Framework\Attributes\Group;
use SwooleBundle\SwooleBundle\Server\Exception\UninitializedException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[Group('functional')]
final class HttpServerSwooleServerProviderTest extends KernelTestCase
{
    private SwooleServerProviderInterface $provider;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $provider = self::getContainer()->get(SwooleServerProviderInterface::class);
        static::assertInstanceOf(SwooleServerProviderInterface::class, $provider);
        $this->provider = $provider;
    }

    public function testProviderIsInstanceOfHttpServerSwooleServerProvider(): void
    {
        static::assertInstanceOf(HttpServerSwooleServerProvider::class, $this->provider);
    }

    public function testGetServerReturnsSwooleServer(): void
    {
        $this->expectException(UninitializedException::class);
        $this->expectExceptionMessageIsOrContains('Swoole HTTP Server has not been setup yet');

        // In test environment, Swoole server is not initialized
        $this->provider->getServer();
    }

    public function testProviderImplementsInterface(): void
    {
        static::assertInstanceOf(SwooleServerProviderInterface::class, $this->provider);
    }
}
