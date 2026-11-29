<?php

namespace App\Services\ChatAi;

final readonly class ChatToolOutcome
{
    /**
     * @param  string  $content  balasan untuk pengguna, disusun aplikasi (bukan model)
     * @param  array<string, mixed>  $log  data baris tool_execution_logs
     */
    public function __construct(
        public string $content,
        public ?int $batchId,
        public array $log,
    ) {
    }
}
