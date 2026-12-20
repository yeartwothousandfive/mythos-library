<?php

declare(strict_types=1);

namespace Mythos\Core;

/**
 * Lightweight pre-database anti-bot and vulnerability-scanner guard.
 *
 * Blocks known AI crawlers, web scrapers, SEO bots, headless automation tools,
 * missing User-Agents, and common exploit probe paths with HTTP 403 before
 * establishing a database connection or creating a session row.
 */
final class BotGuard
{
    /** @var list<string> Lowercased User-Agent substrings to block */
    private const BLOCKED_UA_SIGNATURES = [
        // AI & LLM crawlers / training scrapers
        'gptbot',
        'chatgpt-user',
        'oai-searchbot',
        'claudebot',
        'claude-web',
        'anthropic-ai',
        'bytespider',
        'ccbot',
        'google-extended',
        'perplexitybot',
        'meta-externalagent',
        'meta-externalfetcher',
        'facebookexternalhit',
        'applebot-extended',
        'amazonbot',
        'diffbot',
        'cohere-ai',
        'omgilibot',
        'timpibot',
        'youbot',
        'ai2bot',
        'friendlycrawler',
        'img2dataset',
        'webz.io',

        // Search engine, archive & SEO crawlers
        'googlebot',
        'bingbot',
        'yandexbot',
        'baiduspider',
        'duckduckbot',
        'slurp',
        'sogou',
        'exabot',
        'ia_archiver',
        'archive.org_bot',
        'ahrefsbot',
        'semrushbot',
        'mj12bot',
        'dotbot',
        'petalbot',
        'blexbot',
        'dataforseobot',
        'seznambot',
        'rogerbot',
        'screaming frog',
        'siteauditbot',
        'barkrowler',
        'bingpreview',
        'mediapartners-google',
        'adsbot-google',

        // Generic scrapers, headless browsers & vulnerability scanners
        'scrapy',
        'python-requests',
        'python-urllib',
        'aiohttp',
        'httpx',
        'libwww-perl',
        'apache-httpclient',
        'wget/',
        'httrack',
        'nutch',
        'headlesschrome',
        'phantomjs',
        'playwright',
        'puppeteer',
        'selenium',
        'sqlmap',
        'nikto',
        'nmap',
        'masscan',
        'zgrab',
        'nuclei',
        'wpscan',
        'gobuster',
        'dirbuster',
        'ffuf',
        'feroxbuster',
        'acunetix',
        'nessus',
        'openvas',
        'censysinspect',
        'shodan',
        'internetmeasurement',
        'l9explore',
        'expanse',
    ];

    /** @var list<string> Exact or prefix probe paths commonly hit by automated scanners */
    private const BLOCKED_PATH_PREFIXES = [
        '/.env',
        '/.git',
        '/.svn',
        '/.hg',
        '/.aws',
        '/.ds_store',
        '/.htaccess',
        '/.htpasswd',
        '/wp-admin',
        '/wp-login',
        '/wp-content',
        '/wp-includes',
        '/wordpress',
        '/xmlrpc.php',
        '/phpmyadmin',
        '/pma',
        '/adminer',
        '/cgi-bin',
        '/vendor/',
        '/composer.json',
        '/composer.lock',
        '/dockerfile',
        '/docker-compose',
        '/actuator',
        '/telescope',
        '/server-status',
        '/server-info',
        '/backup.sql',
        '/dump.sql',
    ];

    /** @var list<string> Disallowed probe file extensions (Mythos uses extensionless routes) */
    private const BLOCKED_EXTENSIONS = [
        '.php',
        '.phtml',
        '.asp',
        '.aspx',
        '.jsp',
        '.cgi',
        '.env',
        '.sql',
        '.bak',
        '.old',
        '.orig',
        '.swp',
        '.ini',
        '.yml',
        '.yaml',
    ];

    /**
     * Returns a short reason code if the request should be blocked with 403, or null if allowed.
     */
    public static function inspect(Request $request): ?string
    {
        $path = strtolower($request->path());

        // Never interfere with Render liveness / readiness health endpoints
        if ($path === '/health' || $path === '/health/ready') {
            return null;
        }

        // Allow Telegram Bot API webhook POSTs (Telegram often omits User-Agent; controller enforces secret token)
        if ($path === '/webhook/telegram' && $request->method() === 'POST') {
            return null;
        }

        // 1. Block known scanner / exploit probe paths immediately
        if (self::isBlockedProbePath($path)) {
            return 'probe_path';
        }

        // 2. Inspect User-Agent
        $ua = trim((string) ($request->header('user-agent') ?? ''));
        if ($ua === '') {
            return 'empty_ua';
        }

        $uaLower = strtolower($ua);

        // Allow Mythos companion Android app regardless of device Build.MODEL tokens
        if (str_starts_with($uaLower, 'mythosandroid/')) {
            return null;
        }

        // Allow Render's own internal Go-http-client readiness probe on /
        if ($path === '/' && str_starts_with($uaLower, 'go-http-client/')) {
            return null;
        }

        foreach (self::BLOCKED_UA_SIGNATURES as $sig) {
            if (str_contains($uaLower, $sig)) {
                return 'blocked_ua';
            }
        }

        return null;
    }

    public static function shouldBlock(Request $request): bool
    {
        return self::inspect($request) !== null;
    }

    public static function blockedResponse(): Response
    {
        return new Response(403, '', [
            'Cache-Control' => 'no-store',
        ]);
    }

    private static function isBlockedProbePath(string $lowerPath): bool
    {
        $decoded = strtolower(rawurldecode($lowerPath));
        foreach ([$lowerPath, $decoded] as $candidate) {
            if (str_contains($candidate, '..')) {
                return true;
            }

            foreach (self::BLOCKED_PATH_PREFIXES as $prefix) {
                if ($candidate === $prefix || str_starts_with($candidate, $prefix . '/') || str_starts_with($candidate, $prefix . '.')) {
                    return true;
                }
            }

            foreach (self::BLOCKED_EXTENSIONS as $ext) {
                if (str_ends_with($candidate, $ext)) {
                    return true;
                }
            }
        }

        return false;
    }
}
