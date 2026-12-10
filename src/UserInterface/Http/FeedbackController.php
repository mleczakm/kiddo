<?php

declare(strict_types=1);

namespace App\UserInterface\Http;

use App\Application\Feedback\FeedbackAnswers;
use App\Entity\User;
use Novaway\Bundle\FeatureFlagBundle\Manager\FeatureManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The 0–10 rating form: "new" is a rating given on the person's own initiative, a ULID is a survey the site asked
 * about (bubble or e-mail). A link from an e-mail needs signing in to the recipient's account.
 */
#[IsGranted('ROLE_USER')]
final class FeedbackController extends AbstractController
{
    public function __construct(
        private readonly FeedbackAnswers $answers,
        private readonly FeedbackForm $form,
        private readonly FeatureManager $featureManager,
    ) {}

    /**
     * @throws NotFoundHttpException
     * @throws \LogicException
     * @throws \InvalidArgumentException
     * @throws \Random\RandomException
     * @throws \Doctrine\DBAL\Exception
     * @throws \Symfony\Component\HttpFoundation\Exception\BadRequestException
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     * @throws \ValueError
     */
    #[Route(
        path: ['pl' => '/opinia/{id}', 'en' => '/feedback/{id}'],
        name: 'feedback_survey',
        requirements: ['id' => 'new|[0-9A-HJKMNP-TV-Z]{26}'],
        methods: ['GET', 'POST'],
    )]
    public function survey(Request $request, string $id): Response
    {
        $user = $this->customer();
        $survey = $id === 'new' ? null : $this->answers->survey($user, $id);
        if ($id !== 'new' && $survey === null) {
            return $this->render('feedback/survey.html.twig', ['unavailable' => true], new Response(status: 404));
        }
        $answered = $survey->answered ?? false;
        $form = $this->form->blank($request);
        if ($request->isMethod('POST') && !$answered) {
            $form = $this->form->read($request, $form, $this->validToken($request));
            $saved = $form['error'] === null ? $this->form->save($user, $survey, $form) : null;
            if (is_string($saved)) {
                return $this->redirectToRoute('feedback_survey', ['id' => $saved], Response::HTTP_SEE_OTHER);
            }
            $form['error'] ??= $saved?->getMessage();
        }

        return $this->render(
            'feedback/survey.html.twig',
            [
                'unavailable' => false,
                'survey' => $survey,
                'general' => $survey === null,
                'answered' => $answered,
                'form' => $form,
                'optedOut' => $this->answers->isOptedOut($user),
                'returnTo' => $request->getPathInfo(),
            ],
            new Response(status: $form['error'] === null ? 200 : 422),
        );
    }

    /**
     * "Don't ask me for ratings" and back; the person returns to the page they were on.
     *
     * @throws NotFoundHttpException
     * @throws \LogicException
     * @throws \Doctrine\DBAL\Exception
     * @throws \Symfony\Component\HttpFoundation\Exception\BadRequestException
     */
    #[Route(
        path: ['pl' => '/opinia-ustawienia', 'en' => '/feedback-preferences'],
        name: 'feedback_preferences',
        methods: ['POST'],
    )]
    public function preferences(Request $request): Response
    {
        $user = $this->customer();
        if ($this->validToken($request)) {
            match ($request->request->getString('ask')) {
                '1' => $this->answers->optIn($user),
                default => $this->answers->optOut($user),
            };
        }
        $return = FeedbackForm::localPath($request->request->getString('return'));

        return (
            $return === null
                ? $this->redirectToRoute('feedback_survey', ['id' => 'new'], Response::HTTP_SEE_OTHER)
                : $this->redirect($return, Response::HTTP_SEE_OTHER)
        );
    }

    /** @throws \Symfony\Component\HttpFoundation\Exception\BadRequestException */
    private function validToken(Request $request): bool
    {
        return $this->isCsrfTokenValid(FeedbackForm::CSRF_ID, $request->request->getString('_token'));
    }

    /**
     * @throws NotFoundHttpException
     * @throws \LogicException
     */
    private function customer(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$this->featureManager->isEnabled('product_feedback')) {
            throw $this->createNotFoundException();
        }

        return $user;
    }
}
