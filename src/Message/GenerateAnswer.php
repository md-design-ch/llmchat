<?php
declare(strict_types=1);

namespace App\Message;

final readonly class GenerateAnswer
{
    public function __construct(public int $generationId) {}
}
