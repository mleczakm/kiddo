<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A day on which a customer opened a page of the signed-in site. Only aggregates of it are ever shown
 * ({@see \App\Application\Feedback\ProductFeedback::summary()}); rows older than 90 days are purged.
 */
#[ORM\Entity]
#[ORM\Table(name: 'feedback_active_day')]
#[ORM\Index(columns: ['day'], name: 'idx_feedback_active_day_day')]
class FeedbackActiveDay
{
    public function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\Id]
        #[ORM\Column(type: 'date_immutable')]
        private \DateTimeImmutable $day,
    ) {}

    public function getUser(): User
    {
        return $this->user;
    }

    public function getDay(): \DateTimeImmutable
    {
        return $this->day;
    }
}
