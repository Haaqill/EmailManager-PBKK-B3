<?php

namespace App\Providers;

use App\Models\BatchPlanItem;
use App\Models\ChatMessage;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\FakeAgentClient;
use App\Services\Agent\HttpAgentClient;
use App\Services\Agent\AgentLauncher;
use App\Services\Llm\LlmClient;
use App\Services\Llm\LlmHealth;
use App\Services\Llm\LlmSettings;
use App\Services\Llm\OllamaModels;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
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
            $driver = config('agent.driver');

            return match ($driver) {
                'fake' => $app->make(FakeAgentClient::class),
                'http' => $this->httpAgent($app),
                default => throw new LogicException('Driver agen tidak dikenal. Pilihan: fake, http.'),
            };
        });
    }

    /**
     * AGENT_URL/AGENT_TOKEN dari .env bila diisi (dev); bila kosong dan agen dibundel,
     * pakai agen yang dijalankan AgentLauncher.
     */
    private function httpAgent($app): HttpAgentClient
    {
        $launcher = $app->make(AgentLauncher::class);
        $bundled = $launcher->enabled();

        return new HttpAgentClient(
            $app->make(HttpFactory::class),
            $bundled ? $launcher->url() : (string) config('agent.url'),
            $bundled ? $launcher->token() : (string) config('agent.token'),
            (int) config('agent.timeout', 10),
        );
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
    }
}
