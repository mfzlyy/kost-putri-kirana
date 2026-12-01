<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
| Produksi di belakang nginx + Cloudflare Tunnel: header X-Forwarded-* harus dipercaya
| agar URL, cookie aman, dan IP klien benar.
*/

it('mempercayai header X-Forwarded dari proxy', function () {
    Route::get('/_uji/proxy', fn (Request $request) => [
        'aman' => $request->isSecure(),
        'ip' => $request->ip(),
        'url' => url('/masuk'),
    ]);

    $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.5'])
        ->withHeaders([
            'X-Forwarded-For' => '203.0.113.7',
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'contoh.trycloudflare.com',
            'X-Forwarded-Port' => '443',
        ])
        ->getJson('/_uji/proxy')
        ->assertOk()
        ->assertJson([
            'aman' => true,
            'ip' => '203.0.113.7',
            'url' => 'https://contoh.trycloudflare.com/masuk',
        ]);
});
