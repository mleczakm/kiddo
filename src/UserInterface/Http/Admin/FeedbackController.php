<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Admin;

use App\Application\Feedback\FeedbackPolicy;
use App\Application\Feedback\FeedbackRating;
use App\Application\Feedback\FeedbackReport;
use App\Application\Feedback\FeedbackSource;
use Novaway\Bundle\FeatureFlagBundle\Manager\FeatureManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Customer activity and ratings: aggregates only, no names (see FeedbackPolicy). */
#[IsGranted('ROLE_ADMIN')]
final class FeedbackController extends AbstractController
{
    public function __construct(
        private readonly FeedbackReport $report,
        private readonly FeatureManager $featureManager,
        private readonly TranslatorInterface $translator,
    ) {}

    /**
     * @throws NotFoundHttpException
     * @throws \InvalidArgumentException
     * @throws \Symfony\Component\HttpFoundation\Exception\BadRequestException
     * @throws \Doctrine\DBAL\Exception
     * @throws \Exception
     * @throws \ValueError
     */
    #[Route('/admin/opinie-klientow', name: 'app_admin_feedback', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        if (!$this->featureManager->isEnabled('product_feedback')) {
            throw $this->createNotFoundException();
        }
        $summary = $this->report->summary((int) $request->query->getString('days', '30'), $this->sourceLabel(...));

        return $this->render('admin/feedback/index.html.twig', [
            'summary' => $summary,
            'periods' => FeedbackPolicy::PERIODS,
            'minResponses' => FeedbackRating::MIN_RESPONSES,
        ]);
    }

    /** @throws \InvalidArgumentException */
    private function sourceLabel(FeedbackSource $source): string
    {
        return $this->translator->trans($source->labelKey());
    }
}
