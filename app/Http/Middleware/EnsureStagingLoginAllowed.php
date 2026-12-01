<?php

namespace App\Http\Middleware;

use App\Support\StagingLoginLockdown;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureStagingLoginAllowed
{
    public function __construct(
        private readonly StagingLoginLockdown $lockdown,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if ($user === null || $this->lockdown->allows($user)) {
            return $next($request);
        }

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()
            ->route('login')
            ->with('staging_lockdown', __('auth.staging_lockdown'));
    }
}
