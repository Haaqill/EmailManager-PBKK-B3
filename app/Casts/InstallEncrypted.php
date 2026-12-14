<?php

namespace App\Casts;

use App\Services\Security\InstallEncrypter;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Seperti cast `encrypted`, tetapi memakai kunci instalasi (InstallEncrypter), bukan APP_KEY.
 *
 * @implements CastsAttributes<string|null, string|null>
 */
class InstallEncrypted implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : app(InstallEncrypter::class)->decrypt((string) $value);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : app(InstallEncrypter::class)->encrypt((string) $value);
    }
}
