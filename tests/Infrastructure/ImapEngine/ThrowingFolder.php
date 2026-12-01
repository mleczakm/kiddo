<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\ImapEngine;

use DirectoryTree\ImapEngine\MessageQueryInterface;
use DirectoryTree\ImapEngine\Testing\FakeFolder;

class ThrowingFolder extends FakeFolder
{
    public ?\Throwable $exception = null;

    #[\Override]
    public function messages(): MessageQueryInterface
    {
        throw $this->exception ?? new \ErrorException('Simulated exception');
    }
}
