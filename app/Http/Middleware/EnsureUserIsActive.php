<?php

namespace App\Http\Middleware;

use App\Enums\ToastType;
use App\Support\Toast;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs out a user whose account was deactivated while they were signed in,
 * so stopping an account takes effect on their very next click.
 */
class EnsureUserIsActive
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() && ! $request->user()->is_active) {
            Auth::logout();

            $request->session()->invalidate();
            $request->session()->regenerateToken();

            Toast::flash('أُوقف حسابك. راجع صاحب المخبز.', ToastType::Warning);

            return redirect()->route('login');
        }

        return $next($request);
    }
}
