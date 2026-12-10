<?php

declare(strict_types=1);

namespace App\Application\CommandHandler;

use App\Application\Command\RequestLessonFeedback;
use App\Application\Feedback\FeedbackRequests;
use App\Application\Feedback\LessonFeedbackMailer;
use App\Application\Repository\UserRepositoryInterface;
use App\Entity\User;
use Novaway\Bundle\FeatureFlagBundle\Manager\FeatureManager;

// Tagged as a message handler by services.yaml (everything directly under Application/CommandHandler/).
// The rationing (once a week per family across e-mail and the site, never after "don't ask me") is FeedbackRequests'.
final readonly class RequestLessonFeedbackHandler
{
    public function __construct(
        private FeedbackRequests $requests,
        private UserRepositoryInterface $users,
        private LessonFeedbackMailer $mailer,
        private FeatureManager $featureManager,
    ) {}

    /**
     * @throws \Doctrine\DBAL\Exception
     * @throws \InvalidArgumentException
     * @throws \Symfony\Component\Routing\Exception\RouteNotFoundException
     * @throws \Symfony\Component\Routing\Exception\MissingMandatoryParametersException
     * @throws \Symfony\Component\Routing\Exception\InvalidParameterException
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     * @throws \ValueError
     */
    public function __invoke(RequestLessonFeedback $_command): void
    {
        if (!$this->featureManager->isEnabled('product_feedback')) {
            return;
        }
        $asks = $this->requests->askAboutFinishedLessons(function (int $id): ?User {
            $user = $this->users->find($id);

            return $user instanceof User ? $user : null;
        });
        foreach ($asks as $ask) {
            $this->mailer->send($ask['user'], $ask['survey']);
        }
    }
}
