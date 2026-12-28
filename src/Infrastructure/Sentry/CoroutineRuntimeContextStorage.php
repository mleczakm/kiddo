<?php

declare(strict_types=1);

namespace App\Infrastructure\Sentry;

use Sentry\SentrySdk;
use Sentry\State\RuntimeContext;
use Sentry\State\RuntimeContextStorageInterface;
use Swoole\Coroutine;
use Swoole\Coroutine\Context;

/**
 * Keeps Sentry's per-request context (hub, scope, trace, buffered metrics) in the coroutine handling
 * the request.
 *
 * Without a registered storage the SDK keeps "the current context" in one process-wide slot, which is
 * only correct when a worker handles one request at a time. Swoole overlaps them: a /health check
 * arriving while another request waited on I/O joined that request's context, overwrote its route and
 * trace, and discarded the context when it ended (WARSZTATOWNIA-D6).
 *
 * Swoole frees the coroutine's context together with the coroutine, so nothing outlives a request that
 * never reached kernel.terminate.
 */
final class CoroutineRuntimeContextStorage implements RuntimeContextStorageInterface
{
    /** For code running outside any coroutine (console commands), where executions never overlap. */
    private ?RuntimeContext $processContext = null;

    /**
     * Used as the configurator of the Sentry hub service, see IsolateSentryContextPerCoroutinePass.
     */
    public static function register(): void
    {
        SentrySdk::setRuntimeContextStorage(new self());
    }

    #[\Override]
    public function get(): ?RuntimeContext
    {
        $coroutine = self::coroutineContext();
        if ($coroutine === null) {
            return $this->processContext;
        }

        /** @var mixed $context */
        $context = $coroutine[self::class] ?? null;

        return $context instanceof RuntimeContext ? $context : null;
    }

    #[\Override]
    public function set(RuntimeContext $runtimeContext): void
    {
        $coroutine = self::coroutineContext();
        if ($coroutine === null) {
            $this->processContext = $runtimeContext;

            return;
        }

        $coroutine[self::class] = $runtimeContext;
    }

    #[\Override]
    public function remove(): ?RuntimeContext
    {
        $context = $this->get();

        $coroutine = self::coroutineContext();
        if ($coroutine === null) {
            $this->processContext = null;

            return $context;
        }

        unset($coroutine[self::class]);

        return $context;
    }

    /**
     * @return Context|null null outside a coroutine
     */
    private static function coroutineContext(): ?Context
    {
        /** @var mixed $context */
        $context = Coroutine::getContext();

        return $context instanceof Context ? $context : null;
    }
}
