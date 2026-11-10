<?php

namespace App\Http\Controllers\Auth;

use App\Enums\ToastType;
use App\Http\Controllers\Controller;
use App\Support\Toast;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class LogoutController extends Controller
{
    /**
     * Sign the user out and discard the session, so nothing from it
     * can be reused by the next person at the same computer.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // Written to the new, empty session, for the sign-in page.
        Toast::flash('سُجّل خروجك.', ToastType::Info);

        return redirect()->route('login');
    }
}
