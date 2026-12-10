<?php

declare(strict_types=1);

namespace App\Application\Feedback;

/** A rating that cannot be stored as given; the message is a translation key (messages domain) shown next to the form. */
final class InvalidFeedback extends \DomainException {}
