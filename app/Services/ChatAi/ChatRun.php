<?php

namespace App\Services\ChatAi;

use Illuminate\Support\Facades\Cache;

/**
 * Status satu giliran jawaban obrolan yang berjalan di antrean (lihat GenerateChatReply).
 *
 * Job menulis status, teks sementara, dan galat ke cache; komponen ChatAgent membacanya lewat
 * wire:poll. Dengan begitu server PHP (satu request sekali jalan) tidak tertahan menunggu LLM.
 */
class ChatRun
{
    public const ERROR_UNAVAILABLE = 'Layanan AI sedang tidak tersedia. Pesan Anda sudah tersimpan; silakan coba lagi.';

    /** Batas umur penanda "sedang berjalan"; lewat dari ini dianggap pekerja mati. */
    public const TTL_SECONDS = 420;

    /**
     * Tandai giliran baru dimulai (dipanggil sebelum job dikirim).
     */
    public static function begin(int $sessionId): void
    {
        Cache::forget(self::key('error', $sessionId));
        Cache::put(self::key('run', $sessionId), time(), self::TTL_SECONDS);
        Cache::put(self::key('progress', $sessionId), ['status' => 'Menunggu giliran…', 'text' => ''], self::TTL_SECONDS);
    }

    public static function running(int $sessionId): bool
    {
        return Cache::has(self::key('run', $sessionId));
    }

    /**
     * @return array{status: string, text: string}
     */
    public static function progress(int $sessionId): array
    {
        $saved = Cache::get(self::key('progress', $sessionId));

        return [
            'status' => is_array($saved) && is_string($saved['status'] ?? null) ? $saved['status'] : '',
            'text' => is_array($saved) && is_string($saved['text'] ?? null) ? $saved['text'] : '',
        ];
    }

    public static function update(int $sessionId, ?string $status = null, ?string $text = null): void
    {
        $current = self::progress($sessionId);
        Cache::put(self::key('progress', $sessionId), [
            'status' => $status ?? $current['status'],
            'text' => $text ?? $current['text'],
        ], self::TTL_SECONDS);
    }

    public static function fail(int $sessionId, string $message): void
    {
        Cache::put(self::key('error', $sessionId), $message, self::TTL_SECONDS);
    }

    public static function error(int $sessionId): ?string
    {
        $error = Cache::get(self::key('error', $sessionId));

        return is_string($error) ? $error : null;
    }

    public static function end(int $sessionId): void
    {
        Cache::forget(self::key('run', $sessionId));
        Cache::forget(self::key('progress', $sessionId));
    }

    private static function key(string $name, int $sessionId): string
    {
        return "chat-{$name}:{$sessionId}";
    }
}
