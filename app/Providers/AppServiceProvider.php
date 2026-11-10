<?php

namespace App\Providers;

use App\Enums\DefaultRole;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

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
        // The bakery owner may do everything, always — including permissions
        // added in the future. Returning null for everyone else lets the
        // normal permission check decide.
        Gate::before(fn (User $user): ?bool => $user->hasRole(DefaultRole::Owner) ? true : null);
    }
}
