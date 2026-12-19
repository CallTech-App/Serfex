<?php

namespace App\Http\Middleware;

use App\Services\Security\RememberedBrowsers;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a remembered browser back in when its session has ended
 * ("Beni hatırla", RememberedBrowsers). It runs before the sign-in is
 * checked, so the page asked for opens as if the session were still
 * there.
 *
 * Laravel's own remember cookie from before this (400 days) is never
 * read again: it is taken off the request and the browser is told to
 * delete it.
 */
class RememberBrowser
{
    public function __construct(private readonly RememberedBrowsers $browsers) {}

    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('web');
        $old = $guard->getRecallerName();
        if ($request->cookies->has($old)) {
            $request->cookies->remove($old);
            Cookie::queue(Cookie::forget($old));
        }
        if ($request->hasSession() && $guard->guest()) {
            $this->browsers->signIn($request);
        }

        return $next($request);
    }
}
