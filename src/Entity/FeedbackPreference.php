<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * When the person was last interrupted with a request for a rating (in-app bubble or e-mail), and whether they asked
 * not to be asked. The row is also the lock that makes "at most once per cooldown" hold across tabs and workers.
 */
#[ORM\Entity]
#[ORM\Table(name: 'feedback_preference')]
class FeedbackPreference
{
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $lastAskedAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $optedOutAt = null;

    public function __construct(
        #[ORM\Id]
        #[ORM\OneToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $user,
    ) {}

    public function getUser(): User
    {
        return $this->user;
    }

    public function getLastAskedAt(): ?\DateTimeImmutable
    {
        return $this->lastAskedAt;
    }

    public function getOptedOutAt(): ?\DateTimeImmutable
    {
        return $this->optedOutAt;
    }
}
