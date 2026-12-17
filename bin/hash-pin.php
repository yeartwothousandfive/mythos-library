#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

echo "=== Mythos Library — 6-Digit PIN Hash Generator ===\n\n";
echo "Enter a 6-digit PIN (digits 0-9 only): ";

// Try to hide terminal input on Unix-like systems
$isUnix = DIRECTORY_SEPARATOR === '/';
if ($isUnix && function_exists('posix_isatty') && @posix_isatty(STDIN)) {
    @shell_exec('stty -echo');
    $pin = trim((string) fgets(STDIN));
    @shell_exec('stty echo');
    echo "\n";
} else {
    $pin = trim((string) fgets(STDIN));
}

if (!preg_match('/^\d{6}$/', $pin)) {
    fwrite(STDERR, "\nError: PIN must be exactly 6 numeric digits (e.g., 482913).\n");
    exit(1);
}

echo "Confirm 6-digit PIN: ";
if ($isUnix && function_exists('posix_isatty') && @posix_isatty(STDIN)) {
    @shell_exec('stty -echo');
    $confirm = trim((string) fgets(STDIN));
    @shell_exec('stty echo');
    echo "\n";
} else {
    $confirm = trim((string) fgets(STDIN));
}

if (!hash_equals($pin, $confirm)) {
    fwrite(STDERR, "\nError: PIN entries did not match.\n");
    exit(1);
}

if (defined('PASSWORD_ARGON2ID')) {
    $algo = constant('PASSWORD_ARGON2ID');
    $options = ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 1];
    $algoLabel = 'Argon2id';
} else {
    $algo = PASSWORD_BCRYPT;
    $options = ['cost' => 12];
    $algoLabel = 'bcrypt (cost 12)';
}

$hash = password_hash($pin, $algo, $options);
$encoded = base64_encode($hash);
$appKey = bin2hex(random_bytes(32));

echo "\nGenerated secure {$algoLabel} PIN hash.\n";

echo "\nCopy these values into your local .env file or Render Environment dashboard:\n\n";
echo "PIN_HASH_B64={$encoded}\n";
echo "APP_KEY={$appKey}\n\n";
echo "Important: Never commit your PIN, PIN_HASH_B64, or APP_KEY to GitHub.\n";
