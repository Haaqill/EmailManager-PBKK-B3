<?php

namespace App\Services\Llm;

use App\Events\LlmKeyChanged;
use App\Models\AppSetting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;

/**
 * Kunci LLM yang diisi pengguna lewat Pengaturan (per instalasi, terenkripsi).
 *
 * Kunci tersimpan mengesampingkan LLM_SENOPATI_KEY dari .env tanpa mengubah
 * config/services.php: LlmClient dan LlmHealth menerima config lewat applyTo().
 * Tanpa kunci tersimpan, nilai dari .env tetap dipakai.
 */
class LlmSettings
{
    public const SENOPATI_KEY = 'llm.senopati.api_key';

    public const KEY_MAX = 500;

    /** Kunci Senopati yang disimpan lewat Pengaturan, atau null bila belum ada. */
    public function senopatiKey(): ?string
    {
        try {
            $value = AppSetting::query()->where('key', self::SENOPATI_KEY)->first()?->value;
        } catch (QueryException|DecryptException) {
            // Tabel belum dimigrasi, atau kunci instalasi hilang sehingga nilai lama tak terbaca.
            return null;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function hasStoredKey(): bool
    {
        return $this->senopatiKey() !== null;
    }

    public function setSenopatiKey(string $key): void
    {
        AppSetting::query()->updateOrCreate(['key' => self::SENOPATI_KEY], ['value' => $key]);
        LlmKeyChanged::dispatch();
    }

    public function forgetSenopatiKey(): void
    {
        AppSetting::query()->where('key', self::SENOPATI_KEY)->delete();
        LlmKeyChanged::dispatch();
    }

    /**
     * config('services.llm') dengan kunci Senopati tersimpan (bila ada) menggantikan nilai .env.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public function applyTo(array $config): array
    {
        $key = $this->senopatiKey();
        if ($key !== null) {
            $config['senopati'] = [...(is_array($config['senopati'] ?? null) ? $config['senopati'] : []), 'api_key' => $key];
        }

        return $config;
    }
}
