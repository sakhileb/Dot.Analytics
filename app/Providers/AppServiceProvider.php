<?php

namespace App\Providers;

use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\ReverifyWithInfoDot;
use App\Models\DataSource;
use App\Models\User;
use App\Observers\DataSourceObserver;
use App\Services\AiModelRouter;
use App\Services\BusinessDnaService;
use App\Services\CrossPlatformIntelligenceService;
use App\Services\CurrencyService;
use App\Services\IntelligenceEngineService;
use App\Services\ReportGenerationService;
use App\Support\EssentialCron;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Intelligence services as singletons — one instance per request
        $this->app->singleton(IntelligenceEngineService::class);
        $this->app->singleton(AiModelRouter::class);

        $this->app->singleton(CrossPlatformIntelligenceService::class, fn ($app) => new CrossPlatformIntelligenceService(
            $app->make(IntelligenceEngineService::class),
            $app->make(AiModelRouter::class),
        )
        );

        $this->app->singleton(BusinessDnaService::class, fn ($app) => new BusinessDnaService(
            $app->make(IntelligenceEngineService::class),
            $app->make(AiModelRouter::class),
        )
        );

        $this->app->singleton(ReportGenerationService::class);

        $this->app->singleton(CurrencyService::class);

    }

    public function boot(): void
    {
        EssentialCron::listen();

        $this->prepareIntelligenceStore();

        // R-50: Livewire updates from a page in the signed-in area carry that page's entitlement check with them.
        // The InfoDot re-check rides along too, so a page left polling cannot outlive the working-day window (EA-1, S-02).
        Livewire::addPersistentMiddleware([ReverifyWithInfoDot::class, EnsureCompanyEntitled::class]);

        // Register model observer for audit logging and domain events
        DataSource::observe(DataSourceObserver::class);

        // ─── Gates — action-level authorisation ───────────────────────────────
        // Team owners and admins can manage the intelligence layer.
        // Members get read-only access.

        Gate::define('manage-platforms', fn ($user) => $this->isTeamOwnerOrAdmin($user)
        );

        Gate::define('run-intelligence-engines', fn ($user) => $this->isTeamOwnerOrAdmin($user)
        );

        Gate::define('generate-briefing', fn ($user) => $this->isTeamOwnerOrAdmin($user)
        );

        Gate::define('view-audit-logs', fn ($user) => $this->isTeamOwnerOrAdmin($user)
        );

        Gate::define('manage-recommendations', fn ($user) => $this->isTeamOwnerOrAdmin($user)
        );

        Gate::define('manage-alerts', fn ($user) => $user->administersTeam($user->currentTeam)
        );

        Gate::define('manage-reports', fn ($user) => $user->administersTeam($user->currentTeam)
        );

        // The running of the platform itself, across every tenant. A team role must never grant it.
        Gate::define('operate-platform', fn ($user) => $user->isPlatformOperator()
        );

        // Working inside the layer without managing it (owner, admin, editor; never the
        // read-only viewer): saved reports can be run, dashboards arranged, and the
        // Intelligence box asked, which spends AI budget.
        Gate::define('ask-intelligence', fn ($user) => $user->contributesTo($user->currentTeam)
        );

        Gate::define('edit-dashboards', fn ($user) => $user->contributesTo($user->currentTeam)
        );

        Gate::define('run-reports', fn ($user) => $user->contributesTo($user->currentTeam)
        );

        Gate::define('view-intelligence', fn ($user) =>
            // Every member of the team, viewers included
            $user->currentTeam !== null && $user->belongsToTeam($user->currentTeam)
        );

        // Public pages: generous for people, tight for anything that looks like extraction. Cached pages still count.
        RateLimiter::for('public', fn (Request $request) => Limit::perMinute(240)->by($request->ip()));
        RateLimiter::for('public-search', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));

        // SSO token redemption: unauthenticated, so key by IP.
        RateLimiter::for('ecosystem-auth', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        // A snapshot call before its signature is checked. Refused calls count too, so a stranger cannot fill the log.
        RateLimiter::for('analytics-ingest-edge', fn (Request $request) => Limit::perMinute(240)->by($request->ip()));

        // API rate limiters
        RateLimiter::for('analytics-api', function (Request $request) {
            $user = $request->user();

            return $user
                ? Limit::perMinute(120)->by($user->id)
                : Limit::perMinute(20)->by($request->ip());
        });

        RateLimiter::for('analytics-ingest', function (Request $request) {
            $user = $request->user();

            return $user
                ? Limit::perMinute(300)->by($user->id)  // Higher limit for ingest webhooks
                : Limit::perMinute(10)->by($request->ip());
        });

        RateLimiter::for('analytics-ai', function (Request $request) {
            $user = $request->user();

            return $user
                ? Limit::perMinute(10)->by($user->id)   // AI calls are expensive
                : Limit::perMinute(2)->by($request->ip());
        });
    }

    /** The public library keeps its own SQLite file. Make its folder and file so the first collection has somewhere to write. */
    private function prepareIntelligenceStore(): void
    {
        if (config('intelligence.connection') !== 'intel' || config('database.connections.intel.driver') !== 'sqlite') {
            return;
        }

        $path = (string) config('database.connections.intel.database');

        if ($path !== '' && $path !== ':memory:' && ! is_file($path)) {
            @mkdir(dirname($path), 0775, true);
            @touch($path);
        }
    }

    private function isTeamOwnerOrAdmin(User $user): bool
    {
        return $user->administersTeam($user->currentTeam);
    }
}
