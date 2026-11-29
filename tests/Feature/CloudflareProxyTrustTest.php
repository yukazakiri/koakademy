<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

afterEach(function (): void {
    TrustProxies::flushState();
});

it('restores the visitor scheme and address behind Cloudflare', function (): void {
    Route::get('/_cloudflare-probe', fn (Request $request) => response()->json([
        'secure' => $request->isSecure(),
        'ip' => $request->ip(),
        'host' => $request->getHost(),
        'port' => $request->getPort(),
    ]));

    TrustProxies::at(['10.0.1.7']);

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.7'])
        ->withHeaders([
            'X-Forwarded-Proto' => 'http',
            'X-Forwarded-Port' => '80',
            'X-Forwarded-For' => '172.64.213.12',
            'CF-Visitor' => '{"scheme":"https"}',
            'CF-Connecting-IP' => '203.0.113.42',
        ])
        ->get('/_cloudflare-probe')
        ->assertOk()
        ->assertJson([
            'secure' => true,
            'ip' => '203.0.113.42',
            'host' => 'localhost',
            'port' => 443,
        ]);
});

it('does not trust Cloudflare headers from a non-Cloudflare hop', function (): void {
    Route::get('/_cloudflare-probe', fn (Request $request) => response()->json([
        'secure' => $request->isSecure(),
        'ip' => $request->ip(),
        'host' => $request->getHost(),
        'port' => $request->getPort(),
    ]));

    TrustProxies::at(['10.0.1.7']);

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.7'])
        ->withHeaders([
            'X-Forwarded-Proto' => 'http',
            'X-Forwarded-Port' => '80',
            'X-Forwarded-For' => '198.51.100.10',
            'CF-Visitor' => '{"scheme":"https"}',
            'CF-Connecting-IP' => '203.0.113.42',
        ])
        ->get('/_cloudflare-probe')
        ->assertOk()
        ->assertJson([
            'secure' => false,
            'ip' => '198.51.100.10',
            'host' => 'localhost',
            'port' => 80,
        ]);
});

it('does not trust Cloudflare headers without a trusted proxy', function (): void {
    Route::get('/_cloudflare-probe', fn (Request $request) => response()->json([
        'secure' => $request->isSecure(),
        'ip' => $request->ip(),
        'host' => $request->getHost(),
        'port' => $request->getPort(),
    ]));

    TrustProxies::at(['10.0.1.7']);

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.20'])
        ->withHeaders([
            'X-Forwarded-Proto' => 'http',
            'X-Forwarded-Port' => '80',
            'X-Forwarded-For' => '172.64.213.12',
            'CF-Visitor' => '{"scheme":"https"}',
            'CF-Connecting-IP' => '203.0.113.42',
        ])
        ->get('/_cloudflare-probe')
        ->assertOk()
        ->assertJson([
            'secure' => false,
            'ip' => '198.51.100.20',
            'host' => 'localhost',
            'port' => 80,
        ]);
});

it('keeps http when the visitor connected over http', function (): void {
    Route::get('/_cloudflare-probe', fn (Request $request) => response()->json([
        'secure' => $request->isSecure(),
        'ip' => $request->ip(),
        'host' => $request->getHost(),
        'port' => $request->getPort(),
    ]));

    TrustProxies::at(['10.0.1.7']);

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.7'])
        ->withHeaders([
            'X-Forwarded-Proto' => 'http',
            'X-Forwarded-Port' => '80',
            'X-Forwarded-For' => '172.64.213.12',
            'CF-Visitor' => '{"scheme":"http"}',
            'CF-Connecting-IP' => '203.0.113.42',
        ])
        ->get('/_cloudflare-probe')
        ->assertOk()
        ->assertJson([
            'secure' => false,
            'ip' => '203.0.113.42',
            'host' => 'localhost',
            'port' => 80,
        ]);
});
