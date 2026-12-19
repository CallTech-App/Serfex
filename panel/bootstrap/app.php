<?php

use App\Http\Middleware\NoIndex;
use App\Http\Middleware\RememberBrowser;
use App\Http\Middleware\SetLocale;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Deploy webhooks come from Git providers and CI, not from a form.
        $middleware->validateCsrfTokens(except: ['hooks/*']);
        // The Güncellemeler page follows an update through the maintenance
        // it puts the panel in.
        $middleware->preventRequestsDuringMaintenance(except: ['settings/updates/progress/*', 'ayarlar/guncellemeler/ilerleme/*']);
        // A browser that ticked "Beni hatırla" is let back in before the
        // sign-in is checked (RememberBrowser). Then the person's language,
        // the server's, or the browser's (SetLocale).
        $middleware->web(append: [RememberBrowser::class, SetLocale::class]);
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: RememberBrowser::class);
        // No page of the panel is ever listed by a search engine. First in
        // line, so the maintenance page of an update is marked too.
        $middleware->prepend(NoIndex::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
