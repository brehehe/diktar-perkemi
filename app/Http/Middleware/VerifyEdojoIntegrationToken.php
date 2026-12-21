<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyEdojoIntegrationToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $configuredToken = (string) (config('services.edojo.token') ?: config('elpj.token', ''));

        if ($configuredToken === '') {
            return response()->json([
                'message' => 'E-Dojo integration token is not configured.',
            ], 503);
        }

        $bearer = (string) $request->bearerToken();

        if ($bearer === '' || ! hash_equals($configuredToken, $bearer)) {
            return response()->json([
                'message' => 'Unauthorized integration token.',
            ], 401);
        }

        return $next($request);
    }
}
