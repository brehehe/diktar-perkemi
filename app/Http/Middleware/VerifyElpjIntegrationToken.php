<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyElpjIntegrationToken
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $configuredToken = (string) config('elpj.token');

        abort_if($configuredToken === '', 503, 'Integrasi e-LPJ belum dikonfigurasi.');
        abort_unless(
            is_string($request->bearerToken()) && hash_equals($configuredToken, $request->bearerToken()),
            401,
            'Token integrasi e-LPJ tidak valid.',
        );

        return $next($request);
    }
}
