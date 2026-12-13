<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateUi
{
    public function handle(Request $request, Closure $next): Response
    {
        // shortcut: open when LANMON_UI_TOKEN is unset for local dev; set token or reverse-proxy auth in production.
        $expected = (string) config('lanmon.ui_token', '');
        if ($expected === '') {
            return $next($request);
        }

        $provided = (string) ($request->bearerToken() ?? $request->header('X-UI-Token', ''));
        if ($provided === '' || ! hash_equals($expected, $provided)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        return $next($request);
    }
}
