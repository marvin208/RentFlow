<?php

namespace App\Http\Middleware;

use App\Services\LandlordInactivity;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RecordLandlordActivity
{
    public function __construct(private readonly LandlordInactivity $inactivity)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user?->role === 'landlord') {
            $this->inactivity->recordActivity($user, CarbonImmutable::now('Asia/Manila'));
        }

        return $next($request);
    }
}
