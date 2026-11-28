<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EnsurePermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();
        abort_unless($user, 403, 'You are not authorized for this feature.');
        $deniedStatus = 403;
        if (end($permissions) === '404') {
            array_pop($permissions);
            $deniedStatus = 404;
        }

        foreach ($permissions as $permissionName) {
            $permission = DB::table('permission_catalog')
                ->where('permission_name', $permissionName)
                ->first(['default_roles']);
            $roles = $permission?->default_roles ? json_decode($permission->default_roles, true) : [];
            $roleAllowed = is_array($roles) && in_array($user->role, $roles, true);
            $userAllowed = DB::table('user_permissions')
                ->where('user_id', $user->id)
                ->where('permission_name', $permissionName)
                ->exists();

            if ($roleAllowed || $userAllowed) {
                return $next($request);
            }
        }

        abort($deniedStatus, $deniedStatus === 404 ? 'Not found.' : 'You are not authorized for this feature.');
    }
}
