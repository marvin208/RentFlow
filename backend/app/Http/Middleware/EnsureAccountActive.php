<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccountActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $canContinue = $user && (
            $user->status === 'active'
            || ($user->role === 'landlord' && $user->status === 'inactive_warning')
        );
        if (! $canContinue) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            abort(403, 'This account is not active.');
        }
        return $next($request);
    }
}
