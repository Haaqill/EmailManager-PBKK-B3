<?php

namespace App\Providers;

use App\Models\BatchPlanItem;
use App\Models\ChatMessage;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentProcess;
use App\Services\Agent\FakeAgentClient;
use App\Services\Agent\HttpAgentClient;
use App\Services\Llm\LlmClient;
use App\Services\Llm\LlmHealth;
use App\Services\Llm\LlmSettings;
use App\Services\Llm\OllamaModels;
use App\Services\Security\InstallEncrypter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use LogicException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Kunci instalasi di folder data pengguna; tidak pernah ikut installer.
        $this->app->singleton(InstallEncrypter::class, fn ($app) => new InstallEncrypter(
            storage_path('app' . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'install.key'),
            $app->make('encrypter'),
        ));

        // Kunci Senopati dari Pengaturan (LlmSettings) mengesampingkan .env; config/services.php tetap.
        $this->app->singleton(LlmClient::class, fn ($app) => new LlmClient(
            $app->make(HttpFactory::class),
            $app->make(LlmSettings::class)->applyTo((array) config('services.llm', [])),
        ));

        $this->app->bind(LlmHealth::class, fn ($app) => new LlmHealth(
            $app->make(HttpFactory::class),
            $app->make(LlmSettings::class)->applyTo((array) config('services.llm', [])),
        ));

        $this->app->bind(OllamaModels::class, fn ($app) => new OllamaModels(
            $app->make(HttpFactory::class),
            (array) config('services.llm.ollama', []),
        ));

        $this->app->bind(AgentClient::class, function ($app) {
            // Aplikasi desktop: selalu agen beku bawaan, dengan token per komputer.
            $desktop = $app->make(AgentProcess::class);
            if ($desktop->bundled()) {
                return new HttpAgentClient(
                    $app->make(HttpFactory::class),
                    $desktop->url(),
                    $desktop->token(),
                    (int) config('agent.timeout', 10),
                );
            }

            $driver = config('agent.driver');

            return match ($driver) {
                'fake' => $app->make(FakeAgentClient::class),
                'http' => new HttpAgentClient(
                    $app->make(HttpFactory::class),
                    (string) config('agent.url'),
                    (string) config('agent.token'),
                    (int) config('agent.timeout', 10),
                ),
                default => throw new LogicException('Driver agen tidak dikenal. Pilihan: fake, http.'),
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Relation::enforceMorphMap([
            'user' => User::class,
            'chat_message' => ChatMessage::class,
            'batch_plan_item' => BatchPlanItem::class,
        ]);

        Model::preventLazyLoading(! $this->app->isProduction());

        Gate::define('admin', fn (User $user): bool => $user->isAdmin());

        // Banner demo dan pilihan driver lain membaca agent.driver; di desktop agen asli selalu ada.
        if ($this->app->make(AgentProcess::class)->bundled()) {
            config(['agent.driver' => 'http']);
        }
    }
}
