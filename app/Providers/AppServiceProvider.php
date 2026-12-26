<?php

namespace App\Providers;

use App\Enums\DefaultRole;
use App\Enums\ToastType;
use App\Http\Middleware\EnsurePasswordIsChanged;
use App\Http\Middleware\EnsureUserIsActive;
use App\Models\User;
use App\Services\SettingsService;
use App\Support\RefusedInDemo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Livewire\Component;
use Livewire\Livewire;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One instance per request, so settings are read from the database once.
        $this->app->scoped(SettingsService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Strict models in the tests: a relation loaded one model at a time
        // across a list (an N+1 query), a field dropped because it is not
        // fillable, or a column read that was never selected each fails, so
        // none slips into a screen. Never on a running site: a path the tests
        // do not reach must not become an error page for a visitor.
        Model::shouldBeStrict($this->app->runningUnitTests());

        // The password policy for every screen that sets a password.
        Password::defaults(fn (): Password => Password::min(8)->letters()->numbers());

        // The one place that answers "may this user do X?". It runs before
        // every `can()` / `@can` / `Gate::authorize()` check, in this order.
        // (Spatie's own gate hook is switched off in config/permission.php so
        // that nothing can answer before the first rule.)
        Gate::before(function (User $user, string $ability): ?bool {
            // 1. A deactivated account may do nothing, whatever its roles.
            if (! $user->is_active) {
                return false;
            }

            // 2. The bakery owner may do everything, always — including
            //    permissions added in the future.
            if ($user->hasRole(DefaultRole::Owner)) {
                return true;
            }

            // 3. Everyone else: allowed if a role or a direct grant gives the
            //    permission. Null (not false) leaves abilities that are not
            //    permissions, such as policies, to Laravel.
            return $user->checkPermissionTo($ability) ?: null;
        });

        // What the demo site refuses, from any screen, is said in a toast.
        Livewire::listen('exception', function (Component $component, Throwable $exception, callable $stopPropagation): void {
            if ($exception instanceof RefusedInDemo) {
                $component->dispatch('toast', message: $exception->getMessage(), type: ToastType::Info->value);
                $stopPropagation();
            }
        });

        // Livewire actions go to its own update route, not the page's route.
        // Tell Livewire to re-run this check on those requests too, so a user
        // who was deactivated, or whose password was changed, while a page is
        // open cannot keep using that page.
        Livewire::addPersistentMiddleware([
            AuthenticateSession::class,
            EnsureUserIsActive::class,
            EnsurePasswordIsChanged::class,
        ]);
    }
}
