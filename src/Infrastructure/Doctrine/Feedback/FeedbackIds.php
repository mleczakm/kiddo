<?php

declare(strict_types=1);

namespace App\Infrastructure\Doctrine\Feedback;

use Symfony\Component\Uid\Ulid;

/** Survey ids leave the database as base32 ULIDs (the URL form) and come back as UUIDs (the column type). */
final class FeedbackIds
{
    public const string TS = 'Y-m-d H:i:s';

    private function __construct() {}

    /** @throws \Symfony\Component\Uid\Exception\InvalidArgumentException */
    public static function toUuid(string $id): ?string
    {
        return Ulid::isValid($id) ? Ulid::fromString($id)->toRfc4122() : null;
    }

    /** @throws \Symfony\Component\Uid\Exception\InvalidArgumentException */
    public static function toUrl(string $uuid): string
    {
        return Ulid::fromString($uuid)->toBase32();
    }
}
