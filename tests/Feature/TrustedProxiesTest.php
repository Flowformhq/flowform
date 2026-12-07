<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

function setTrustedProxiesEnv(?string $value): void
{
    if ($value === null) {
        putenv('TRUSTED_PROXIES');
        unset($_ENV['TRUSTED_PROXIES'], $_SERVER['TRUSTED_PROXIES']);

        return;
    }

    putenv("TRUSTED_PROXIES={$value}");
    $_ENV['TRUSTED_PROXIES'] = $_SERVER['TRUSTED_PROXIES'] = $value;
}

beforeEach(function () {
    Route::get('/_test/client-ip', fn () => request()->ip());
});

afterEach(function () {
    setTrustedProxiesEnv(null);
});

test('by default the immediate proxy is trusted, so the forwarded client IP is used', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
        ->withHeader('X-Forwarded-For', '203.0.113.9')
        ->get('/_test/client-ip')
        ->assertSee('203.0.113.9');
});

test('by default a client-supplied X-Forwarded-For entry before the proxy one is ignored', function () {
    // An appending proxy (e.g. nginx $proxy_add_x_forwarded_for) passes the client's spoofed value through.
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
        ->withHeader('X-Forwarded-For', '1.2.3.4, 203.0.113.9')
        ->get('/_test/client-ip')
        ->assertSee('203.0.113.9')
        ->assertDontSee('1.2.3.4');
});

test('with no trusted proxies a spoofed X-Forwarded-For is ignored', function () {
    setTrustedProxiesEnv('');
    $this->refreshApplication();
    Route::get('/_test/client-ip', fn () => request()->ip());

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
        ->withHeader('X-Forwarded-For', '203.0.113.9')
        ->get('/_test/client-ip')
        ->assertSee('198.51.100.7')
        ->assertDontSee('203.0.113.9');
});

test('only listed proxies are trusted', function () {
    setTrustedProxiesEnv('10.0.0.0/8, 192.168.1.1');
    $this->refreshApplication();
    Route::get('/_test/client-ip', fn () => request()->ip());

    $this->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])
        ->withHeader('X-Forwarded-For', '203.0.113.9')
        ->get('/_test/client-ip')
        ->assertSee('203.0.113.9');

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
        ->withHeader('X-Forwarded-For', '203.0.113.9')
        ->get('/_test/client-ip')
        ->assertSee('198.51.100.7');
});

test('with no trusted proxies a *.on-forge.com Host does not make Laravel trust every proxy', function () {
    setTrustedProxiesEnv('');
    $this->refreshApplication();
    Route::get('/_test/client-ip', fn () => request()->ip());

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
        ->withHeader('X-Forwarded-For', '203.0.113.9')
        ->get('http://evil.on-forge.com/_test/client-ip')
        ->assertSee('198.51.100.7')
        ->assertDontSee('203.0.113.9');
});

test('by default an IPv6 immediate proxy is trusted', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8::5'])
        ->withHeader('X-Forwarded-For', '1.2.3.4, 2001:db8::9')
        ->get('/_test/client-ip')
        ->assertSee('2001:db8::9')
        ->assertDontSee('1.2.3.4');
});

test('a proxy chain needs every hop listed; the default resolves to the outer proxy', function () {
    $chain = ['REMOTE_ADDR' => '10.0.0.5'];
    $xff = '1.2.3.4, 203.0.113.9, 173.245.48.1';

    $this->withServerVariables($chain)->withHeader('X-Forwarded-For', $xff)
        ->get('/_test/client-ip')
        ->assertSee('173.245.48.1');

    setTrustedProxiesEnv('10.0.0.0/8, 173.245.48.0/20');
    $this->refreshApplication();
    Route::get('/_test/client-ip', fn () => request()->ip());

    $this->withServerVariables($chain)->withHeader('X-Forwarded-For', $xff)
        ->get('/_test/client-ip')
        ->assertSee('203.0.113.9')
        ->assertDontSee('1.2.3.4');
});

test('by default X-Forwarded-Proto and X-Forwarded-Host from the immediate proxy are honoured', function () {
    Route::get('/_test/scheme', fn () => response()->json([
        'secure' => request()->isSecure(),
        'host' => request()->getHost(),
        'url' => url('/x'),
    ]));

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
        ->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'forms.example.org'])
        ->get('http://localhost/_test/scheme')
        ->assertExactJson(['secure' => true, 'host' => 'forms.example.org', 'url' => 'https://forms.example.org/x']);
});
