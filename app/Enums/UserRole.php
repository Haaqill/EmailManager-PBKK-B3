<?php

namespace App\Enums;

/**
 * Peran aplikasi. Pengguna baru selalu tester; admin hanya diberikan lewat
 * `php artisan app:set-role` (tidak pernah dari form registrasi).
 */
enum UserRole: string
{
    case Admin = 'admin';
    case Tester = 'tester';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Admin',
            self::Tester => 'Tester',
        };
    }
}
