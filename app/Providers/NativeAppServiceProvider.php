<?php

namespace App\Providers;

use App\Services\Agent\AgentLauncher;
use Native\Desktop\Facades\Window;
use Native\Desktop\Contracts\ProvidesPhpIni;

class NativeAppServiceProvider implements ProvidesPhpIni
{
    /**
     * Executed once the native application has been booted.
     * Use this method to open windows, register global shortcuts, etc.
     */
    public function boot(): void
    {
        Window::open()
            ->title('AGIM - Agentic Gmail Inbox Manager')
            ->width(1280)
            ->height(850);

        // Agen Python (Gmail) ikut menyala bersama aplikasi.
        app(AgentLauncher::class)->start();
    }

    /**
     * Return an array of php.ini directives to be set.
     */
    public function phpIni(): array
    {
        return [
        ];
    }
}
