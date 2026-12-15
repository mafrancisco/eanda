<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Forces users with a temporary password to set a new one first. */
class EnsurePasswordIsChanged
{
    private const ALLOWED = ['password.change', 'password.change.update', 'logout'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->must_change_password && ! $request->routeIs(self::ALLOWED)) {
            return redirect()->route('password.change');
        }

        return $next($request);
    }
}
