<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePasswordChangeComplete
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->must_change_password && ! $request->is('api/profile/password')) {
            return response()->json([
                'message' => 'Change your temporary password before continuing.',
                'must_change_password' => true,
            ], 403);
        }

        return $next($request);
    }
}
