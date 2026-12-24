<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** Anonymous identity: an unguessable id in an HttpOnly cookie. Stands in for real login. */
class IdentifyVisitor
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = $request->cookie('sid');
        $known = is_string($id) && Str::isUuid($id);
        $id = $known ? strtolower($id) : (string) Str::uuid();
        $request->attributes->set('userId', $id);

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');
        if (! $known) {
            $response->headers->setCookie(cookie('sid', $id, 60 * 24 * 30, httpOnly: true, sameSite: 'lax'));
        }

        return $response;
    }
}
