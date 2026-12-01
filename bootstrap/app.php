<?php

use App\Http\Middleware\PastikanAkunAktif;
use App\Http\Middleware\PastikanPeran;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Produksi berada di belakang nginx dan Cloudflare Tunnel; skema https dan IP klien dibaca dari X-Forwarded-*.
        $middleware->trustProxies(at: '*');

        $middleware->alias([
            'peran' => PastikanPeran::class,
            'akun.aktif' => PastikanAkunAktif::class,
        ]);

        // Pengguna yang sudah login dan membuka /login langsung ke halaman utama perannya.
        $middleware->redirectUsersTo(
            fn (Request $request) => route($request->user()->peran->halamanUtama()),
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
