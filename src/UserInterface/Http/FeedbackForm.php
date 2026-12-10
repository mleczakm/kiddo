<?php

declare(strict_types=1);

namespace App\UserInterface\Http;

use App\Application\Feedback\FeedbackAnswers;
use App\Application\Feedback\FeedbackSurveyView;
use App\Application\Feedback\InvalidFeedback;
use App\Entity\User;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Reads and stores the rating form for {@see FeedbackController}. */
final readonly class FeedbackForm
{
    public const string CSRF_ID = 'feedback';

    public function __construct(
        private FeedbackAnswers $answers,
    ) {}

    /**
     * The form as first shown: "?score=N" (the e-mail's score links) only preselects the score.
     *
     * @return array{score: ?int, comment: string, key: string, error: ?string}
     *
     * @throws \Random\RandomException
     * @throws \Symfony\Component\HttpFoundation\Exception\BadRequestException
     */
    public function blank(Request $request): array
    {
        $score = $request->query->getString('score');

        return [
            'score' => ctype_digit($score) ? (int) $score : null,
            'comment' => '',
            'key' => bin2hex(random_bytes(16)),
            'error' => null,
        ];
    }

    /**
     * @param array{score: ?int, comment: string, key: string, error: ?string} $form
     *
     * @return array{score: ?int, comment: string, key: string, error: ?string}
     *
     * @throws \Symfony\Component\HttpFoundation\Exception\BadRequestException
     */
    public function read(Request $request, array $form, bool $tokenValid): array
    {
        $payload = $request->request;
        $score = $payload->getString('score');
        $key = $payload->getString('key');

        return [
            'score' => ctype_digit($score) ? (int) $score : null,
            'comment' => $payload->getString('comment'),
            'key' => $key === '' ? $form['key'] : $key,
            'error' => $tokenValid ? null : 'feedback.error.stale_form',
        ];
    }

    /**
     * @param array{score: ?int, comment: string, key: string, error: ?string} $form
     *
     * @return string|InvalidFeedback the survey to show next, or why the rating was refused
     *
     * @throws NotFoundHttpException the survey is not the person's (any more)
     * @throws \Doctrine\DBAL\Exception
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     * @throws \ValueError
     */
    public function save(User $user, ?FeedbackSurveyView $survey, array $form): string|InvalidFeedback
    {
        try {
            if ($survey === null) {
                return $this->answers->answerGeneral($user, $form['key'], $form['score'], $form['comment']);
            }
            if (!$this->answers->answer($user, $survey->id, $form['score'], $form['comment'])) {
                throw new NotFoundHttpException();
            }

            return $survey->id;
        } catch (InvalidFeedback $e) {
            return $e;
        }
    }

    /** A path on this site to go back to, or null (another site, protocol-relative, control characters). */
    public static function localPath(string $path): ?string
    {
        $local =
            str_starts_with($path, '/')
            && !str_starts_with($path, '//')
            && !str_contains($path, '\\')
            && preg_match('/[\x00-\x1f\x7f]/', $path) !== 1;

        return $local ? $path : null;
    }
}
