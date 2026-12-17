#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/autoload.php';

use Mythos\Config\Config;
use Mythos\Core\Auth;
use Mythos\Core\Csrf;
use Mythos\Core\RateLimiter;
use Mythos\Core\Request;
use Mythos\Core\Response;
use Mythos\Core\Router;
use Mythos\Core\View;

$passed = 0;
$failed = 0;

function assertTrue(bool $condition, string $label): void
{
    global $passed, $failed;
    if ($condition) {
        echo "  [PASS] {$label}\n";
        $passed++;
    } else {
        echo "  [FAIL] {$label}\n";
        $failed++;
    }
}

echo "=== Mythos Library — Phase 1 Foundation Tests ===\n\n";

// 1. Test open-redirect protection on next path
echo "1. Auth::sanitizeNextPath()\n";
assertTrue(Auth::sanitizeNextPath(null) === '/library', 'Defaults null to /library');
assertTrue(Auth::sanitizeNextPath('') === '/library', 'Defaults empty string to /library');
assertTrue(Auth::sanitizeNextPath('/book/42') === '/book/42', 'Allows safe local book path');
assertTrue(Auth::sanitizeNextPath('/read/7?page=3') === '/read/7?page=3', 'Allows safe local reader path with query');
assertTrue(Auth::sanitizeNextPath('//evil.com') === '/library', 'Blocks protocol-relative redirect');
assertTrue(Auth::sanitizeNextPath('https://evil.com') === '/library', 'Blocks external HTTPS redirect');
assertTrue(Auth::sanitizeNextPath('/lock') === '/library', 'Blocks redirect back to /lock');
assertTrue(Auth::sanitizeNextPath("/library\r\nX-Injected: 1") === '/library', 'Blocks header injection newlines');

// 2. Test CSRF token generation & validation
echo "\n2. Csrf token lifecycle\n";
$_SESSION = [];
$token = Csrf::token();
assertTrue(strlen($token) === 64, 'Generates 64-char hex CSRF token');
assertTrue(Csrf::verify($token) === true, 'Verifies matching CSRF token');
assertTrue(Csrf::verify('wrong-token') === false, 'Rejects invalid CSRF token');
assertTrue(Csrf::verify(null) === false, 'Rejects missing CSRF token');
$newToken = Csrf::regenerate();
assertTrue($newToken !== $token && Csrf::verify($newToken) && !Csrf::verify($token), 'Rotates CSRF token cleanly');

// 3. Test Config PIN Base64 decoding
echo "\n3. Config 6-digit PIN hash decoding\n";
$rawHash = password_hash('482913', PASSWORD_DEFAULT);
$config = Config::fromArray(dirname(__DIR__), [
    'APP_ENV' => 'local',
    'APP_KEY' => str_repeat('a', 64),
    'PIN_HASH_B64' => base64_encode($rawHash),
    'SESSION_IDLE_MINUTES' => '15',
]);
assertTrue($config->pinHash() === $rawHash, 'Decodes valid Base64 PIN hash');
assertTrue(password_verify('482913', (string) $config->pinHash()), 'Verifies valid 6-digit PIN');
assertTrue(!password_verify('123456', (string) $config->pinHash()), 'Rejects wrong 6-digit PIN');

$badConfig = Config::fromArray(dirname(__DIR__), ['PIN_HASH_B64' => 'not-a-valid-hash']);
assertTrue($badConfig->pinHash() === null, 'Rejects malformed PIN_HASH_B64');

// 4. Test RateLimiter progressive lockout & Auth route protection (requires pdo_sqlite)
echo "\n4. RateLimiter & Router backend auth guard\n";
if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec(
        'CREATE TABLE auth_attempts (
            id INTEGER PRIMARY KEY,
            failed_count INTEGER NOT NULL DEFAULT 0,
            locked_until INTEGER NULL,
            last_attempt_at INTEGER NULL,
            last_ip_hash TEXT NULL
        )'
    );

    $limiter = new RateLimiter($pdo, $config->appKey());
    $now = 1700000000;

    assertTrue($limiter->remainingLockoutSeconds($now) === 0, 'Starts unlocked');
    for ($i = 1; $i <= 4; $i++) {
        $res = $limiter->recordFailure('203.0.113.5', $now);
        assertTrue($res['locked_seconds'] === 0, "Attempt {$i} does not lock yet");
    }

    $fifth = $limiter->recordFailure('203.0.113.5', $now);
    assertTrue($fifth['locked_seconds'] === 300, '5th failed attempt triggers 5-minute lockout');
    assertTrue($limiter->remainingLockoutSeconds($now + 100) === 200, 'Lockout countdown tracks remaining time');

    for ($i = 6; $i <= 9; $i++) {
        $limiter->recordFailure('203.0.113.5', $now + 400);
    }
    $tenth = $limiter->recordFailure('203.0.113.5', $now + 400);
    assertTrue($tenth['locked_seconds'] === 1800, '10th failed attempt triggers 30-minute lockout');

    $limiter->reset();
    assertTrue($limiter->remainingLockoutSeconds($now + 400) === 0, 'Reset clears lockout state');

    // Router backend guard test
    $_SESSION = [];
    $auth = new Auth($config, $pdo, $limiter);
    $view = new View(dirname(__DIR__) . '/templates');
    $router = new Router();
    $router->get('/library', static fn () => Response::html('PRIVATE_BOOKS'), requireAuth: true);
    $router->post('/heartbeat', static fn () => Response::json(['ok' => true]), requireAuth: true);

    $guestGet = $router->dispatch(new Request('GET', '/library'), $auth, $view);
    assertTrue($guestGet->status() === 302 && $guestGet->header('Location') === '/', 'Unauthenticated GET /library redirects to /');
    assertTrue(!str_contains($guestGet->body(), 'PRIVATE_BOOKS'), 'Private page body is never sent to unauthenticated visitors');

    $guestApi = $router->dispatch(new Request('POST', '/heartbeat', [], [], ['accept' => 'application/json']), $auth, $view);
    assertTrue($guestApi->status() === 401, 'Unauthenticated POST /heartbeat returns 401 JSON');

    // Valid PIN login unlocks private routes
    $loginResult = $auth->attemptLogin('482913', '203.0.113.5');
    assertTrue($loginResult['ok'] === true, 'Valid 6-digit PIN unlocks session');

    $authedGet = $router->dispatch(new Request('GET', '/library'), $auth, $view);
    assertTrue($authedGet->status() === 200 && str_contains($authedGet->body(), 'PRIVATE_BOOKS'), 'Authenticated GET /library succeeds');

    // Lock destroys session
    $auth->lock();
    $afterLock = $router->dispatch(new Request('GET', '/library'), $auth, $view);
    assertTrue($afterLock->status() === 302, 'After lock(), GET /library is immediately blocked again');
} else {
    echo "  [SKIP] pdo_sqlite not installed; skipping in-memory DB tests.\n";
}

echo "\nResults: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
