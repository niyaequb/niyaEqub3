<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Filament\Support\Facades\FilamentView;
use Illuminate\View\View;
use Illuminate\Support\Facades\URL; // Import the URL facade

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Force HTTPS in production to fix asset loading issues
        if (config('app.env') === 'production') {
            URL::forceScheme('https');
        }

        // Super Admin has full control: every permission check passes.
        \Illuminate\Support\Facades\Gate::before(function ($user, $ability) {
            return method_exists($user, 'hasRole') && $user->hasRole('Super Admin') ? true : null;
        });

        \App\Models\EqubPayment::observe(\App\Observers\EqubPaymentObserver::class);
        \App\Models\EqubDraw::observe(\App\Observers\EqubDrawObserver::class);
        // The permanent "who joined which Equb, and when" record.
        \App\Models\EqubMembership::observe(\App\Observers\EqubMembershipObserver::class);

        // Back-office audit trail: every create / update / delete, approval,
        // ban and sign-in made on the admin website. See ActivityLogger.
        \App\Support\Audit\ActivityLogger::register();

        FilamentView::registerRenderHook(
            'panels::body.end',
            fn (): string => \Livewire\Livewire::mount('manual-draw-player'),
        );
    }
}
