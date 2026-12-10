<?php

declare(strict_types=1);

namespace App\Infrastructure\EventSubscriber;

use App\Application\Feedback\FeedbackPolicy;
use App\Application\Feedback\FeedbackRequests;
use App\Entity\User;
use Novaway\Bundle\FeatureFlagBundle\Manager\FeatureManager;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Clock\Clock;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Records the day on which a signed-in customer opened a page (an HTML GET answered 2xx), for the activity figures.
 * Not live-component or internal requests, not staff, not an impersonating administrator. One write per person per
 * day: later requests of the day hit this (long-running) process's memo.
 */
final class FeedbackActiveDaySubscriber
{
    /** @var array<int, true> people already recorded on $recordedDay */
    private array $recorded = [];

    private string $recordedDay = '';

    public function __construct(
        private readonly FeedbackRequests $requests,
        private readonly Security $security,
        private readonly FeatureManager $featureManager,
    ) {}

    /** @throws \Doctrine\DBAL\Exception */
    #[AsEventListener(event: ResponseEvent::class, priority: -100)]
    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest() || !self::isPageView($event->getRequest(), $event->getResponse())) {
            return;
        }
        $user = $this->security->getUser();
        $id = $user instanceof User ? $user->getId() : null;
        if (
            !$user instanceof User
            || $id === null
            || !FeedbackPolicy::isCustomer($user)
            || $this->security->isGranted('IS_IMPERSONATOR')
            || !$this->featureManager->isEnabled('product_feedback')
        ) {
            return;
        }
        $day = Clock::get()->now()->format('Y-m-d');
        if ($day !== $this->recordedDay) {
            $this->recorded = [];
            $this->recordedDay = $day;
        }
        if (array_key_exists($id, $this->recorded)) {
            return;
        }
        $this->requests->recordVisit($user);
        $this->recorded[$id] = true;
    }

    private static function isPageView(Request $request, Response $response): bool
    {
        return (
            $request->isMethod('GET')
            && $response->isSuccessful()
            && str_starts_with((string) $response->headers->get('Content-Type', 'text/html'), 'text/html')
            && !$request->headers->has('X-Live-Component')
            && !str_starts_with($request->getPathInfo(), '/_')
        );
    }
}
