<?php

declare(strict_types=1);

namespace App\Application\Command;

/** Daily: drop active days and surveys past their retention (see ProductFeedback). */
final readonly class PurgeOldFeedback {}
