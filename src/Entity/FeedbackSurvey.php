<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Ulid;

/**
 * One request for a 0–10 rating, or one rating given on the person's own initiative. Written and read through
 * {@see \App\Application\Feedback\FeedbackStore} (plain SQL: asking needs row locks the ORM does not express); this
 * mapping keeps the schema and the migrations in step. See {@see \App\Application\Feedback\ProductFeedback} for the policy.
 */
#[ORM\Entity]
#[ORM\Table(name: 'feedback_survey')]
#[ORM\UniqueConstraint(name: 'uniq_feedback_survey_subject', columns: ['user_id', 'source', 'subject'])]
#[ORM\Index(columns: ['created_at'], name: 'idx_feedback_survey_created')]
#[ORM\Index(columns: ['answered_at'], name: 'idx_feedback_survey_answered')]
#[ORM\Index(columns: ['workshop_id'], name: 'idx_feedback_survey_workshop')]
class FeedbackSurvey
{
    #[ORM\Id]
    #[ORM\Column(type: 'ulid', length: 16)]
    private Ulid $id;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    /** general | booking | lesson */
    #[ORM\Column(type: 'string', length: 16)]
    private string $source;

    /** The booking or booking occurrence asked about, or the client key of a rating given on the person's own initiative. */
    #[ORM\Column(type: 'string', length: 64)]
    private string $subject;

    /** The workshop a lesson rating is about (kept for the per-workshop figures). */
    #[ORM\ManyToOne(targetEntity: LessonMetadata::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?LessonMetadata $workshop = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $promptedAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $answeredAt = null;

    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $score = null;

    #[ORM\Column(type: 'text', options: ['default' => ''])]
    private string $comment = '';

    public function __construct(User $user, string $source, string $subject)
    {
        $this->id = new Ulid();
        $this->user = $user;
        $this->source = $source;
        $this->subject = $subject;
        $this->createdAt = \Symfony\Component\Clock\Clock::get()->now();
    }

    public function getId(): Ulid
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getSubject(): string
    {
        return $this->subject;
    }

    public function getWorkshop(): ?LessonMetadata
    {
        return $this->workshop;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getPromptedAt(): ?\DateTimeImmutable
    {
        return $this->promptedAt;
    }

    public function getAnsweredAt(): ?\DateTimeImmutable
    {
        return $this->answeredAt;
    }

    public function getScore(): ?int
    {
        return $this->score;
    }

    public function getComment(): string
    {
        return $this->comment;
    }
}
