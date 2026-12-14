<?php

namespace App\Services\Security;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use RuntimeException;

/**
 * Enkripsi pengaturan rahasia (kunci Senopati, token agen) dengan kunci milik instalasi ini.
 *
 * APP_KEY ikut terbundel di installer dan sama di semua laptop, karena NativePHP memakainya untuk
 * menandatangani event Electron. Karena itu rahasia tidak dienkripsi dengan APP_KEY, melainkan
 * dengan kunci acak yang dibuat saat pertama dipakai dan disimpan di folder data pengguna
 * (storage NativePHP berada di %APPDATA%), sehingga database satu laptop tidak terbaca dengan
 * kunci dari installer.
 */
class InstallEncrypter
{
    private const CIPHER = 'aes-256-cbc';

    private ?Encrypter $encrypter = null;

    public function __construct(
        private readonly string $keyPath,
        private readonly Encrypter $appEncrypter,
    ) {
    }

    public function encrypt(string $value): string
    {
        return $this->encrypter()->encryptString($value);
    }

    /**
     * Nilai lama yang masih terenkripsi dengan APP_KEY (sebelum kunci instalasi ada) tetap terbaca,
     * dan tersimpan ulang dengan kunci instalasi saat nilainya ditulis lagi.
     *
     * @throws DecryptException
     */
    public function decrypt(string $payload): string
    {
        try {
            return $this->encrypter()->decryptString($payload);
        } catch (DecryptException $exception) {
            try {
                return $this->appEncrypter->decryptString($payload);
            } catch (DecryptException) {
                throw $exception;
            }
        }
    }

    private function encrypter(): Encrypter
    {
        return $this->encrypter ??= new Encrypter($this->key(), self::CIPHER);
    }

    private function key(): string
    {
        $existing = $this->readKey();
        if ($existing !== null) {
            return $existing;
        }

        $dir = dirname($this->keyPath);
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Folder kunci instalasi tidak bisa dibuat.');
        }

        // Mode "x" gagal bila file sudah ada, jadi dua proses yang membuat bersamaan memakai kunci
        // yang sama: yang kalah membaca kunci milik pemenang.
        $handle = @fopen($this->keyPath, 'x');
        if ($handle === false) {
            // Pemenang mungkin belum selesai menulis; tunggu sebentar sebelum menyerah.
            for ($attempt = 0; $attempt < 20; $attempt++) {
                $key = $this->readKey();
                if ($key !== null) {
                    return $key;
                }
                usleep(50_000);
            }

            throw new RuntimeException('Kunci instalasi tidak bisa dibaca.');
        }

        $key = Encrypter::generateKey(self::CIPHER);
        fwrite($handle, base64_encode($key));
        fclose($handle);
        @chmod($this->keyPath, 0600);

        return $key;
    }

    private function readKey(): ?string
    {
        if (! is_file($this->keyPath)) {
            return null;
        }

        $key = base64_decode(trim((string) file_get_contents($this->keyPath)), true);

        return is_string($key) && Encrypter::supported($key, self::CIPHER) ? $key : null;
    }
}
