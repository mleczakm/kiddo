<?php

declare(strict_types=1);

namespace App\Application\Feedback;

use App\Application\Notification\NotificationSenderInterface;
use App\Application\Templating\TemplateRendererInterface;
use App\Entity\User;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** The e-mail asking about a lesson: eleven score links that open the rating form with the score preselected. */
final readonly class LessonFeedbackMailer
{
    public function __construct(
        private NotificationSenderInterface $notificationSender,
        private TemplateRendererInterface $templateRenderer,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urlGenerator,
    ) {}

    /**
     * @throws \InvalidArgumentException
     * @throws \Symfony\Component\Routing\Exception\RouteNotFoundException
     * @throws \Symfony\Component\Routing\Exception\MissingMandatoryParametersException
     * @throws \Symfony\Component\Routing\Exception\InvalidParameterException
     */
    public function send(User $user, FeedbackSurveyView $survey): void
    {
        $url = $this->urlGenerator->generate(
            'feedback_survey',
            ['id' => $survey->id, '_locale' => 'pl'],
            UrlGeneratorInterface::ABSOLUTE_URL,
        );
        $this->notificationSender->send(
            $user->getEmail(),
            $this->translator->trans('lesson_feedback.subject', ['lessonTitle' => $survey->workshopTitle], 'emails'),
            $this->templateRenderer->render('email/lesson-feedback.html.twig', [
                'name' => $user->getName(),
                'lessonTitle' => $survey->workshopTitle,
                'url' => $url,
                'scores' => range(0, 10),
            ]),
        );
    }
}
