<?php

declare(strict_types=1);

namespace App\UserInterface\Twig;

use App\Application\Feedback\FeedbackPolicy;
use App\Application\Feedback\FeedbackRequests;
use App\Application\Feedback\FeedbackSurveyView;
use App\Entity\User;
use Novaway\Bundle\FeatureFlagBundle\Manager\FeatureManager;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * feedback_widget() tells the layout whether to show the floating rating button; feedback_prompt() reserves the
 * question for the bubble (at most one a week, see FeedbackPolicy). Neither applies to staff or to an administrator
 * impersonating a parent: their clicks are not the parent's.
 */
final class FeedbackExtension extends AbstractExtension
{
    public function __construct(
        private readonly FeedbackRequests $requests,
        private readonly FeatureManager $featureManager,
        private readonly Security $security,
        private readonly RequestStack $requestStack,
    ) {}

    #[\Override]
    public function getFunctions(): array
    {
        return [
            new TwigFunction('feedback_widget', $this->widget(...)),
            new TwigFunction('feedback_prompt', $this->prompt(...)),
        ];
    }

    public function widget(): bool
    {
        return $this->customer() !== null;
    }

    /**
     * @throws \Doctrine\DBAL\Exception
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     * @throws \ValueError
     */
    public function prompt(): ?FeedbackSurveyView
    {
        $user = $this->customer();
        $request = $this->requestStack->getMainRequest();
        if (
            $user === null
            || $request === null
            || !$request->isMethod('GET')
            || in_array($request->attributes->get('_route'), ['feedback_survey', 'feedback_preferences'], true)
        ) {
            return null;
        }

        return $this->requests->takePrompt($user);
    }

    private function customer(): ?User
    {
        $user = $this->security->getUser();
        $eligible =
            $user instanceof User
            && FeedbackPolicy::isCustomer($user)
            && !$this->security->isGranted('IS_IMPERSONATOR')
            && $this->featureManager->isEnabled('product_feedback');

        return $eligible ? $user : null;
    }
}
