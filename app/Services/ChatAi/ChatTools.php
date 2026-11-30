<?php

namespace App\Services\ChatAi;

use App\Models\User;
use App\Services\Agent\BatchStarter;

/**
 * Tool yang boleh dipanggil model Obrolan. Hanya satu: memulai batch proses email.
 *
 * Model tidak bisa menyetujui, menjalankan, atau membatalkan apa pun; itu hanya lewat
 * tombol di kartu review. Hasil tool tidak dikirim balik ke model, dan pesan balasan
 * disusun di sini (bukan oleh model), jadi model tidak pernah melihat subjek atau isi
 * email dan tidak bisa salah melaporkan hasilnya.
 */
class ChatTools
{
    public const START_BATCH = 'start_email_batch';

    public const DEFAULT_COUNT = 5;

    public function __construct(private readonly BatchStarter $starter)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function definitions(): array
    {
        return [[
            'type' => 'function',
            'function' => [
                'name' => self::START_BATCH,
                'description' => 'Mulai memproses email terbaru yang belum dibaca di inbox Gmail pengguna: '
                    . 'agen mengklasifikasi dan menyusun usulan aksi, lalu pengguna meninjaunya. Panggil hanya '
                    . 'bila pengguna jelas meminta email di inbox-nya diproses. Tidak menjalankan aksi apa pun.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'max_results' => [
                            'type' => 'integer',
                            'minimum' => 1,
                            'maximum' => $this->max(),
                            'description' => 'Jumlah email terbaru yang diproses. Bila pengguna tidak menyebut, pakai '
                                . self::DEFAULT_COUNT . '.',
                        ],
                    ],
                    'required' => ['max_results'],
                ],
            ],
        ]];
    }

    /**
     * Jalankan tool pertama yang dikenal. Null bila tidak ada tool yang dikenal.
     *
     * @param  list<array{id: ?string, name: string, arguments: string}>  $calls
     */
    public function run(User $user, array $calls): ?ChatToolOutcome
    {
        foreach ($calls as $call) {
            if ($call['name'] === self::START_BATCH) {
                return $this->startBatch($user, $call);
            }
        }

        return null;
    }

    /**
     * @param  array{id: ?string, name: string, arguments: string}  $call
     */
    private function startBatch(User $user, array $call): ChatToolOutcome
    {
        $started = hrtime(true);
        $count = $this->count($call['arguments']);
        $max = $this->max();

        if ($count === null) {
            return new ChatToolOutcome(
                content: "Jumlah email harus 1 sampai {$max}. Sebutkan jumlahnya, misalnya \"proses 5 email terbaru\".",
                batchId: null,
                log: $this->log($call, ['max_results' => null], 'failed', 'invalid_arguments', $started),
            );
        }

        $result = $this->starter->start($user, $count);
        if ($result->batch === null) {
            $content = 'Proses email belum bisa dimulai: ' . $result->errorMessage;
            if ($result->errorCode === 'gmail_not_connected') {
                $content .= ' Buka [Pengaturan](' . route('pengaturan') . ') untuk menghubungkan Gmail.';
            }

            return new ChatToolOutcome(
                content: $content,
                batchId: null,
                log: $this->log($call, ['max_results' => $count], 'failed', $result->errorCode ?? 'start_failed', $started),
            );
        }

        return new ChatToolOutcome(
            content: "Proses **{$count} email terbaru** sudah dimulai. Tinjau usulannya di kartu di bawah. "
                . 'Tidak ada yang dijalankan sebelum Anda menyetujuinya.',
            batchId: $result->batch->id,
            log: $this->log($call, ['max_results' => $count], 'success', null, $started, ['batch_id' => $result->batch->id]),
        );
    }

    /**
     * Jumlah email dari argumen tool, atau null bila tidak valid. Argumen kosong memakai bawaan.
     */
    private function count(string $arguments): ?int
    {
        $decoded = trim($arguments) === '' ? [] : json_decode($arguments, true);
        if (! is_array($decoded)) {
            return null;
        }

        $value = $decoded['max_results'] ?? self::DEFAULT_COUNT;
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }
        if (! is_int($value) || $value < 1 || $value > $this->max()) {
            return null;
        }

        return $value;
    }

    private function max(): int
    {
        return (int) config('agent.max_threads', 10);
    }

    /**
     * Data baris tool_execution_logs. Argumen disimpan dalam bentuk yang sudah divalidasi,
     * bukan teks mentah dari model.
     *
     * @param  array{id: ?string, name: string, arguments: string}  $call
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>|null  $result
     * @return array<string, mixed>
     */
    private function log(array $call, array $arguments, string $status, ?string $error, int|float $started, ?array $result = null): array
    {
        return [
            'tool_name' => self::START_BATCH,
            'tool_call_id' => $call['id'] !== null ? mb_substr($call['id'], 0, 255) : null,
            'arguments' => $arguments,
            'result' => $result,
            'status' => $status,
            'duration_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
            'error_message' => $error,
        ];
    }
}
