<?php

use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use YousefAman\FeedbackBoard\Context\CapturedError;

function fbRoot(): string
{
    return realpath(__DIR__.'/../../..');
}

function fbThrown(): RuntimeException
{
    try {
        throw new RuntimeException('thrown here');
    } catch (RuntimeException $e) {
        return $e;
    }
}

it('cuts URLs in a message down to scheme, host and path', function () {
    expect(CapturedError::scrub('cURL error 28 for https://user:pw@api.pay.test:8443/v1/charge?key=SECRET#top (see log)'))
        ->toBe('cURL error 28 for https://api.pay.test:8443/v1/charge (see log)');
});

it('cuts a URL of any scheme the same way', function () {
    expect(CapturedError::scrub('Connection refused for redis://:pw@cache.internal:6379/0?timeout=5 (retrying)'))
        ->toBe('Connection refused for redis://cache.internal:6379/0 (retrying)');
});

it('leaves a URL with no userinfo, query or fragment as it is', function () {
    expect(CapturedError::scrub('Connection refused for tcp://127.0.0.1:6379'))
        ->toBe('Connection refused for tcp://127.0.0.1:6379');
});

it('removes a password that contains a quote or a parenthesis', function (string $message, string $scrubbed) {
    expect(CapturedError::scrub($message))->toBe($scrubbed);
})->with([
    'quote' => ["redis://:p'w0rd@cache:6379 refused", 'redis://cache:6379 refused'],
    'parenthesis' => ['mysql://app:ab)cd@db.internal/app', 'mysql://db.internal/app'],
]);

it('drops a query or fragment up to the next whitespace, whatever it holds', function (string $message, string $scrubbed) {
    expect(CapturedError::scrub($message))->toBe($scrubbed);
})->with([
    'parenthesis in the query' => [
        'cURL error 28 for https://api.test/search?q=f(x)&api_key=SECRET (see log)',
        'cURL error 28 for https://api.test/search (see log)',
    ],
    'quote in the query' => ["GET https://api.test/search?q=it's&api_key=SECRET failed", 'GET https://api.test/search failed'],
    'parenthesis in the fragment' => ['open https://app.test/docs#f(x)&token=SECRET now', 'open https://app.test/docs now'],
    'parenthesis in the path before the query' => ['GET https://api.test/a(b)?api_key=SECRET failed', 'GET https://api.test/a(b) failed'],
]);

it('cuts a message at 500 characters', function () {
    expect(mb_strlen(CapturedError::scrub(str_repeat('ب', 600))))->toBe(500);
});

it('makes a message valid UTF-8', function () {
    $message = CapturedError::scrub("bad \xB1\x31 bytes");
    expect(mb_check_encoding($message, 'UTF-8'))->toBeTrue()->and(json_encode($message))->not->toBeFalse();
});

it('stores a query exception without its SQL or bindings', function () {
    $e = new QueryException('testing', 'select * from users where email = ?', ['secret@example.com'],
        new PDOException("SQLSTATE[42S22]: Column not found: 1054 Unknown column 'total'"));
    $error = CapturedError::from($e, null, fbRoot());
    expect($error['message'])->toBe("SQLSTATE[42S22]: Column not found: 1054 Unknown column 'total'")
        ->and(json_encode($error))->not->toContain('secret@example.com')->not->toContain('select * from');
});

it('records where it was thrown and the app frames', function () {
    $error = CapturedError::from(fbThrown(), null, fbRoot());
    expect($error['class'])->toBe(RuntimeException::class)
        ->and($error['file'])->toBe('tests/Feature/Context/CapturedErrorTest.php')
        ->and($error['frames'])->each(fn ($f) => $f->toHaveKeys(['file', 'line', 'call'])->not->toHaveKey('args'))
        ->and(collect($error['frames'])->every(fn ($f) => ! str_starts_with($f['file'], 'vendor/')))->toBeTrue()
        ->and(count($error['frames']))->toBeLessThanOrEqual(8)
        ->and(Carbon::parse($error['at'])->diffInSeconds(now()))->toBeLessThan(5);
});

it('makes the file in a closure\'s name relative', function () {
    try {
        (function () {
            throw new RuntimeException('x');
        })();
    } catch (RuntimeException $e) {
    }

    $calls = collect(CapturedError::from($e, null, fbRoot())['frames'])->pluck('call')->implode(' ');

    // From PHP 8.4 a closure's name carries its file and line; before that it is a bare {closure}.
    expect($calls)->toContain(PHP_VERSION_ID >= 80400 ? '{closure:' : '{closure}')->not->toContain(fbRoot());
});

it('leaves file and frames out for an exception from outside the root', function () {
    $root = sys_get_temp_dir().'/fb-outside-'.bin2hex(random_bytes(6));
    mkdir($root);

    try {
        $error = CapturedError::from(fbThrown(), null, $root);
    } finally {
        rmdir($root);
    }

    expect($error)->not->toHaveKeys(['file', 'line', 'frames'])
        ->and($error['message'])->toBe('thrown here');
});

it('describes the request', function () {
    $route = Route::post('/ctx/save', fn () => 'x')->name('ctx.save');
    $request = Request::create('http://localhost/ctx/save?x=1', 'POST');
    $request->setRouteResolver(fn () => $route);

    expect(CapturedError::from(fbThrown(), $request, fbRoot())['request'])
        ->toBe(['method' => 'POST', 'path' => '/ctx/save', 'route' => 'ctx.save']);
});

it('adds the page of a Livewire update request', function () {
    $update = fn (string $referer) => Request::create('http://localhost/livewire/update', 'POST', server: [
        'HTTP_X_LIVEWIRE' => '1', 'HTTP_REFERER' => $referer,
    ]);

    expect(CapturedError::from(fbThrown(), $update('http://localhost/admin/orders/15/edit?tab=1'), fbRoot())['request']['page'])
        ->toBe('/admin/orders/15/edit')
        ->and(CapturedError::from(fbThrown(), $update('https://app.test:8443/admin/orders'), fbRoot())['request']['page'])
        ->toBe('/admin/orders')
        ->and(CapturedError::from(fbThrown(), $update('ftp://localhost/admin/orders'), fbRoot())['request'])
        ->not->toHaveKey('page')
        ->and(CapturedError::from(fbThrown(), $update('//localhost/admin/orders'), fbRoot())['request'])
        ->not->toHaveKey('page');
});

it('strips the base path from the page of an app in a subdirectory', function () {
    $request = Request::create('http://localhost/shop/public/livewire/update', 'POST', server: [
        'SCRIPT_NAME' => '/shop/public/index.php', 'SCRIPT_FILENAME' => '/var/www/shop/public/index.php',
        'HTTP_X_LIVEWIRE' => '1', 'HTTP_REFERER' => 'http://localhost/shop/public/admin/orders',
    ]);

    expect(CapturedError::from(fbThrown(), $request, fbRoot())['request'])
        ->toMatchArray(['path' => '/livewire/update', 'page' => '/admin/orders']);
});

it('leaves out a generated route name and cuts an anonymous class name at its NUL byte', function () {
    $route = Route::get('/ctx/gen', fn () => 'x')->name('generated::abcdef0123456789');
    $request = Request::create('/ctx/gen');
    $request->setRouteResolver(fn () => $route);

    $error = CapturedError::from(new class('x') extends RuntimeException {}, $request, fbRoot());

    expect($error['request'])->not->toHaveKey('route')
        ->and($error['class'])->toBe('RuntimeException@anonymous');
});

it('cuts an anonymous class name at its NUL byte in a frame\'s call', function () {
    $thrower = new class {
        public function go(): never
        {
            throw new RuntimeException('x');
        }
    };

    try {
        $thrower->go();
    } catch (RuntimeException $e) {
        $error = CapturedError::from($e, null, fbRoot());
    }

    $calls = array_column($error['frames'], 'call');
    expect($calls[0])->toBe('class@anonymous->go');
});
