<?php

use App\Enums\BatchStatus;
use App\Jobs\RunBatchOperationJob;
use App\Jobs\SyncBatchStatusJob;
use App\Models\Batch;
use App\Models\ChatSession;
use Illuminate\Foundation\DevCommands;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(function (): void {
    Batch::query()
        ->where(fn ($query) => $query->whereIn('status', BatchStatus::POLLABLE)
            ->orWhereNotNull('pending_operation')->orWhere('agent_error->code', 'operation_outcome_unknown'))
        ->select(['id', 'pending_operation'])
        ->eachById(function (Batch $batch): void {
            if ($batch->pending_operation === null) {
                SyncBatchStatusJob::dispatch($batch->id);
            } else {
                RunBatchOperationJob::dispatch($batch->id, $batch->pending_operation['id']);
            }
        });
})->name('batch:queue-operations')->everyTwoSeconds();

Schedule::command('batches:prune-review-data')->hourly();

// Sesi obrolan yang dihapus pengguna lebih dari ChatSession::RETENTION_DAYS hari lalu dihapus permanen.
Schedule::command('model:prune', ['--model' => [ChatSession::class]])->daily();

DevCommands::artisan('queue:work --sleep=1 --timeout=' . Batch::WORKER_TIMEOUT . ' --tries=1', 'queue');
DevCommands::artisan('queue:work --queue=chat --sleep=1 --timeout=300 --tries=1', 'chat');
DevCommands::artisan('schedule:work', 'scheduler');

// Server agen Python ikut dijalankan bila Laravel memakai driver http dan venv sudah dibuat.
// Agen membaca gmail-agent/.env sendiri; port dan token harus sama dengan .env Laravel.
if (config('agent.driver') === 'http' && config('agent.dev_command')) {
    $python = PHP_OS_FAMILY === 'Windows' ? '.venv\\Scripts\\python.exe' : '.venv/bin/python';
    if (is_file(base_path('gmail-agent/' . str_replace('\\', '/', $python)))) {
        DevCommands::register("cd gmail-agent && {$python} -m app.server", 'agent');
    }
}
