<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Sentry;

use App\Infrastructure\Sentry\CoroutineRuntimeContextStorage;
use App\Tests\Support\RecordingSentryTransport;
use BGalati\MonologSentryHandler\SentryHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\EventType;
use Sentry\Options;
use Sentry\SentryBundle\EventListener\LoginListener;
use Sentry\SentryBundle\EventListener\RequestListener;
use Sentry\SentryBundle\EventListener\RuntimeContextListener;
use Sentry\SentryBundle\EventListener\TracingRequestListener;
use Sentry\SentrySdk;
use Sentry\State\HubAdapter;
use Swoole\Coroutine;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * Coroutines are off in the test environment and SentryBundle is prod-only, so this drives the bundle's
 * real listeners and the real Monolog handler by hand, the way a Swoole worker interleaves two requests.
 */
#[Group('unit')]
final class OverlappingRequestsSentryContextTest extends TestCase
{
    private RecordingSentryTransport $transport;

    #[\Override]
    protected function setUp(): void
    {
        $this->transport = new RecordingSentryTransport();

        SentrySdk::init();
        $options = new Options([
            'dsn' => 'http://key@localhost/1',
            'default_integrations' => false,
            // Without this (or data_collection.user_info) SentryBundle never puts a user on an event.
            'send_default_pii' => true,
        ]);
        HubAdapter::getInstance()->bindClient(
            new ClientBuilder($options)
                ->setTransport($this->transport)
                ->getClient(),
        );
        CoroutineRuntimeContextStorage::register();
    }

    #[\Override]
    protected function tearDown(): void
    {
        SentrySdk::setRuntimeContextStorage(null);
        SentrySdk::init();
    }

    /**
     * @return iterable<string, array{float}>
     */
    public static function healthCheckDurations(): iterable
    {
        yield 'health check still running when the error is logged' => [0.06];
        yield 'health check already finished when the error is logged' => [0.005];
    }

    #[DataProvider('healthCheckDurations')]
    public function testAnErrorKeepsTheContextOfItsOwnRequest(float $healthCheckDuration): void
    {
        $logger = new Logger('request', [new SentryHandler(HubAdapter::getInstance(), Level::Error->value)]);

        Coroutine\run(function () use ($logger, $healthCheckDuration): void {
            Coroutine::create(fn() => $this->handle(
                'POST',
                'https://app.test/admin/preview',
                'ux_live_component',
                'admin',
                static function () use ($logger): void {
                    Coroutine::sleep(0.03);
                    $logger->critical('admin request failed');
                },
            ));
            Coroutine::create(fn() => $this->handle(
                'GET',
                'http://localhost:9501/health',
                'health',
                null,
                static function () use ($logger, $healthCheckDuration): void {
                    Coroutine::sleep($healthCheckDuration);
                    $logger->error('health check failed');
                },
            ));
        });

        $this->assertEventContext(
            'admin request failed',
            'ux_live_component',
            'https://app.test/admin/preview',
            'admin',
        );
        $this->assertEventContext('health check failed', 'health', 'http://localhost:9501/health', null);
    }

    public function testNothingIsLeftBehindForWorkOutsideARequest(): void
    {
        Coroutine\run(function (): void {
            $this->handle('GET', 'http://localhost:9501/health', 'health', 'admin', static function (): void {});
        });

        $logger = new Logger('scheduler', [new SentryHandler(HubAdapter::getInstance(), Level::Error->value)]);
        $logger->error('scheduled job failed');

        $event = $this->event('scheduled job failed');
        static::assertArrayNotHasKey('route', $event->getTags());
        static::assertNull($event->getUser()?->getId());
    }

    public function testContextsOutsideACoroutineStillStartAndEnd(): void
    {
        $storage = new CoroutineRuntimeContextStorage();
        SentrySdk::setRuntimeContextStorage($storage);

        SentrySdk::startContext();
        static::assertSame(SentrySdk::getCurrentRuntimeContext(), $storage->get());

        SentrySdk::endContext();
        static::assertNull($storage->get());
    }

    /**
     * @param \Closure(): void $controller
     */
    private function handle(string $method, string $uri, string $route, ?string $user, \Closure $controller): void
    {
        $hub = HubAdapter::getInstance();
        $contextListener = new RuntimeContextListener($hub);
        $requestListener = new RequestListener($hub);
        $tracingListener = new TracingRequestListener($hub);

        // security.untracked_token_storage is pooled per coroutine, see SwooleStatefulServicesConfigTest.
        $tokenStorage = new TokenStorage();
        if ($user !== null) {
            $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser($user, null), 'main'));
        }

        $kernel = static::createStub(HttpKernelInterface::class);
        $request = Request::create($uri, $method);
        $request->attributes->set('_route', $route);
        $response = new Response();

        $requestEvent = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
        $contextListener->handleKernelRequestEvent($requestEvent);
        $requestListener->handleKernelRequestEvent($requestEvent);
        $tracingListener->handleKernelRequestEvent($requestEvent);
        new LoginListener($hub, $tokenStorage)->handleKernelRequestEvent($requestEvent);
        $requestListener->handleKernelControllerEvent(
            new ControllerEvent($kernel, $controller, $request, HttpKernelInterface::MAIN_REQUEST),
        );

        $controller();

        $tracingListener->handleKernelResponseEvent(
            new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response),
        );
        $terminateEvent = new TerminateEvent($kernel, $request, $response);
        $tracingListener->handleKernelTerminateEvent($terminateEvent);
        $contextListener->handleKernelTerminateEvent($terminateEvent);
    }

    private function assertEventContext(string $message, string $route, string $url, ?string $user): void
    {
        $event = $this->event($message);

        static::assertSame($route, $event->getTags()['route'] ?? null);
        static::assertSame($url, $event->getContexts()['trace']['data']['http.url'] ?? null);
        static::assertSame($user, $event->getUser()?->getId());
    }

    private function event(string $message): Event
    {
        foreach ($this->transport->events as $event) {
            if (
                (string) $event->getType() === (string) EventType::event()
                && str_contains((string) $event->getMessage(), $message)
            ) {
                return $event;
            }
        }

        static::fail("No Sentry event was sent for \"{$message}\".");
    }
}
