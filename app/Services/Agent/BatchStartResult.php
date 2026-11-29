<?php

namespace App\Services\Agent;

use App\Models\Batch;

final readonly class BatchStartResult
{
    private function __construct(
        public ?Batch $batch,
        public ?string $errorMessage,
        public ?string $errorCode,
    ) {
    }

    public static function started(Batch $batch): self
    {
        return new self($batch, null, null);
    }

    public static function failed(string $message, ?string $code = null): self
    {
        return new self(null, $message, $code);
    }
}
