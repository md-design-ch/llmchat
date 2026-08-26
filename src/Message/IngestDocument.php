<?php
declare(strict_types=1);

namespace App\Message;

final readonly class IngestDocument
{
    public function __construct(public int $documentId) {}
}
