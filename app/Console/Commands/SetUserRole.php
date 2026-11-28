<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Satu-satunya cara memberi peran admin. Registrasi selalu membuat tester.
 */
class SetUserRole extends Command
{
    protected $signature = 'app:set-role {email : Email user} {role : admin atau tester}';

    protected $description = 'Ubah peran user (admin atau tester)';

    public function handle(): int
    {
        $role = UserRole::tryFrom((string) $this->argument('role'));
        if ($role === null) {
            $this->error('Peran harus admin atau tester.');

            return self::FAILURE;
        }

        $email = (string) $this->argument('email');
        $user = User::where('email', $email)->first();
        if ($user === null) {
            $this->error("User dengan email {$email} tidak ditemukan.");

            return self::FAILURE;
        }

        $user->forceFill(['role' => $role])->save();
        $this->info("Peran {$user->email} sekarang {$role->label()}.");

        return self::SUCCESS;
    }
}
