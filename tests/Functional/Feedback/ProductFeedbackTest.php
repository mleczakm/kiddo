<?php

declare(strict_types=1);

namespace App\Tests\Functional\Feedback;

use App\Application\Command\RequestLessonFeedback;
use App\Application\CommandHandler\RequestLessonFeedbackHandler;
use App\Application\Feedback\FeedbackAnswers;
use App\Application\Feedback\FeedbackReport;
use App\Application\Feedback\FeedbackRequests;
use App\Application\Feedback\FeedbackSource;
use App\Application\Feedback\InvalidFeedback;
use App\Entity\Booking;
use App\Entity\BookingOccurrence;
use App\Entity\User;
use App\Tests\Assembler\LessonAssembler;
use App\Tests\Assembler\LessonMetadataAssembler;
use App\Tests\Assembler\UserAssembler;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Zenstruck\Mailer\Test\InteractsWithMailer;

#[Group('functional')]
final class ProductFeedbackTest extends KernelTestCase
{
    use InteractsWithMailer;

    private EntityManagerInterface $em;

    private FeedbackRequests $requests;

    private FeedbackAnswers $answers;

    private FeedbackReport $report;

    #[\Override]
    protected function setUp(): void
    {
        Clock::set(new MockClock('2031-03-12 18:00:00'));
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em = $em;
        $container = self::getContainer();
        /** @var FeedbackRequests $requests */
        $requests = $container->get(FeedbackRequests::class);
        $this->requests = $requests;
        /** @var FeedbackAnswers $answers */
        $answers = $container->get(FeedbackAnswers::class);
        $this->answers = $answers;
        /** @var FeedbackReport $report */
        $report = $container->get(FeedbackReport::class);
        $this->report = $report;
    }

    #[\Override]
    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testAsksAboutTheLessonFirstAtMostOnceAWeekAndNeverAboutStaleEvents(): void
    {
        $parent = $this->parent('rodzic@example.com');
        $this->bookLesson($parent, 'Sensoryka maluszka', '2031-03-12 10:00:00');

        $prompt = $this->requests->takePrompt($parent);
        static::assertNotNull($prompt);
        static::assertSame(FeedbackSource::Lesson, $prompt->source);
        static::assertSame('Sensoryka maluszka', $prompt->workshopTitle);
        static::assertNull($this->requests->takePrompt($parent), 'a second tab must not ask again');

        Clock::set(new MockClock('2031-03-20 18:00:00'));
        static::assertNull(
            $this->requests->takePrompt($parent),
            'the booking from eight days ago is too old to ask about',
        );

        $staff = $this->parent('instruktor@example.com', 'ROLE_HOST');
        $this->bookLesson($staff, 'Plastyka', '2031-03-20 10:00:00');
        static::assertNull($this->requests->takePrompt($staff), 'staff are not asked');
    }

    public function testOptOutStopsTheBubbleAndCanBeWithdrawn(): void
    {
        $parent = $this->parent('rodzic2@example.com');
        $this->bookLesson($parent, 'Muzyka', '2031-03-12 10:00:00');

        $this->answers->optOut($parent);
        static::assertTrue($this->answers->isOptedOut($parent));
        static::assertNull($this->requests->takePrompt($parent));

        $this->answers->optIn($parent);
        static::assertNotNull($this->requests->takePrompt($parent));
    }

    public function testAnAnswerBelongsToItsOwnerIsKeptOnceAndTheLinkExpires(): void
    {
        $parent = $this->parent('rodzic3@example.com');
        $other = $this->parent('obcy@example.com');
        $this->bookLesson($parent, 'Ceramika', '2031-03-12 10:00:00');
        $prompt = $this->requests->takePrompt($parent);
        static::assertNotNull($prompt);

        static::assertNull($this->answers->survey($other, $prompt->id), 'someone else\'s link');
        static::assertFalse($this->answers->answer($other, $prompt->id, 3, ''));

        try {
            $this->answers->answer($parent, $prompt->id, 11, '');
            static::fail('a score above 10 was accepted');
        } catch (InvalidFeedback $e) {
            static::assertSame('feedback.error.score', $e->getMessage());
        }
        static::assertTrue($this->answers->answer($parent, $prompt->id, 9, '  Super zajęcia  '));
        static::assertTrue($this->answers->answer($parent, $prompt->id, 0, 'ponowione wysłanie'), 'a retry succeeds');
        $comments = $this->report->summary(7, static fn(FeedbackSource $s): string => $s->value)->comments;
        static::assertSame(
            [[
                'source' => FeedbackSource::Lesson,
                'score' => 9,
                'comment' => 'Super zajęcia',
                'workshop' => 'Ceramika',
            ]],
            $comments,
        );

        $key = str_repeat('k', 32);
        $first = $this->answers->answerGeneral($parent, $key, 10, '');
        static::assertSame(
            $first,
            $this->answers->answerGeneral($parent, $key, 10, ''),
            'a resent form is the same rating',
        );

        Clock::set(new MockClock('2031-04-13 18:00:00'));
        static::assertNull($this->answers->survey($parent, $prompt->id), 'the link expired after 30 days');
    }

    public function testThePanelShowsAggregatesOnlyAndHidesSmallGroups(): void
    {
        $scores = [10, 9, 9, 7, 3];
        foreach ($scores as $i => $score) {
            $parent = $this->parent(sprintf('ocena%d@example.com', $i));
            $this->requests->recordVisit($parent);
            $this->answers->answerGeneral($parent, str_repeat((string) $i, 20), $score, '');
            if ($i < 4) {
                $this->bookLesson($parent, 'Taniec', '2031-03-12 10:00:00');
                $prompt = $this->requests->takePrompt($parent);
                static::assertNotNull($prompt);
                $this->answers->answer($parent, $prompt->id, $score, '');
            }
        }

        $summary = $this->report->summary(7, static fn(FeedbackSource $s): string => $s->value);
        static::assertSame(5, $summary->activity->activeUsers);
        static::assertSame(7, \count($summary->activity->buckets));
        static::assertSame(5, $summary->activity->buckets[6]['activeUsers']);
        $bySource = [];
        foreach ($summary->ratings as $rating) {
            $bySource[$rating->label] = $rating;
        }
        static::assertTrue($bySource['general']->enough());
        static::assertSame(40, $bySource['general']->nps()); // 60% promoters − 20% detractors
        static::assertFalse($bySource['lesson']->enough(), 'four lesson answers are not shown');
        static::assertSame([], $bySource['lesson']->distribution());
        static::assertFalse($summary->workshops[0]->enough());
    }

    public function testTheEveningMailAsksOncePerFamilyAndRespectsTheCooldown(): void
    {
        $parent = $this->parent('mail@example.com');
        $this->bookLesson($parent, 'Eksperymenty', '2031-03-12 10:00:00');
        /** @var RequestLessonFeedbackHandler $handler */
        $handler = self::getContainer()->get(RequestLessonFeedbackHandler::class);

        $handler(new RequestLessonFeedback());
        $this->mailer()->assertSentEmailCount(1);
        $email = $this->mailer()->sentEmails()->first();
        $email->assertTo('mail@example.com');
        $email->assertContains('Eksperymenty');
        $email->assertContains('/opinia/');
        $email->assertContains('?score=10');

        $handler(new RequestLessonFeedback());
        $this->mailer()->assertSentEmailCount(1);
        static::assertNull(
            $this->requests->takePrompt($parent),
            'the e-mail used up the week, the bubble does not ask again',
        );
    }

    private function parent(string $email, string ...$roles): User
    {
        $user = UserAssembler::new()
            ->withEmail($email)
            ->withName('Rodzic')
            ->withRoles(...self::rolesOrCustomer($roles))
            ->assemble();
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function bookLesson(User $user, string $title, string $start): Booking
    {
        $lesson = LessonAssembler::new()
            ->withMetadata(LessonMetadataAssembler::new()->withTitle($title)->withDuration(60)->assemble())
            ->withSchedule(new \DateTimeImmutable($start))
            ->assemble();
        $this->em->persist($lesson);
        $booking = new Booking($user, null, $lesson);
        new \ReflectionProperty($booking, 'status')->setValue($booking, Booking::STATUS_ACTIVE);
        foreach ($booking->getOccurrences() as $occurrence) {
            static::assertInstanceOf(BookingOccurrence::class, $occurrence);
        }
        $this->em->persist($booking);
        $this->em->flush();

        return $booking;
    }

    /**
     * @param array<string> $roles
     *
     * @return array<string>
     */
    private static function rolesOrCustomer(array $roles): array
    {
        return $roles === [] ? ['ROLE_USER'] : $roles;
    }
}
