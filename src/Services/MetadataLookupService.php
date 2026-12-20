<?php

declare(strict_types=1);

namespace Mythos\Services;

use Closure;

/**
 * Zero-dependency online book metadata & cover lookup service.
 * Queries Open Library and Google Books (no API key required) and provides
 * SSRF-safe, allowlisted cover image fetching validated via FileValidator.
 */
final class MetadataLookupService
{
    private const USER_AGENT = 'MythosLibrary/1.0 (Self-Hosted Personal Library)';
    private const TIMEOUT_SECONDS = 8;

    /**
     * Strict HTTPS host allowlist for remote cover previews and downloads (SSRF prevention).
     *
     * @var list<string>
     */
    public const ALLOWED_COVER_HOSTS = [
        'covers.openlibrary.org',
        'books.google.com',
        'books.googleusercontent.com',
        'lh3.googleusercontent.com',
    ];

    /** @var Closure(string, int): array{status: int, body: string, headers: array<string, string>} */
    private Closure $httpGet;

    /**
     * @param (Closure(string, int): array{status: int, body: string, headers: array<string, string>})|null $httpGet
     */
    public function __construct(?Closure $httpGet = null)
    {
        $this->httpGet = $httpGet ?? self::defaultHttpGet(...);
    }

    /**
     * Searches Open Library and/or Google Books and returns normalized book candidates.
     *
     * @return array{
     *     results: list<array<string, mixed>>,
     *     errors: list<string>
     * }
     */
    public function search(string $query, string $provider = 'all', int $limit = 6): array
    {
        $query = trim($query);
        if ($query === '') {
            return ['results' => [], 'errors' => []];
        }

        $limit = max(1, min(10, $limit));
        $provider = strtolower(trim($provider));
        if (!in_array($provider, ['all', 'openlibrary', 'google'], true)) {
            $provider = 'all';
        }

        $results = [];
        $errors = [];

        if ($provider === 'all' || $provider === 'google') {
            try {
                $googleItems = $this->searchGoogleBooks($query, $limit);
                foreach ($googleItems as $item) {
                    $results[] = $item;
                }
            } catch (\Throwable $e) {
                $errors[] = 'Google Books unavailable: ' . $e->getMessage();
            }
        }

        if ($provider === 'all' || $provider === 'openlibrary') {
            try {
                $olItems = $this->searchOpenLibrary($query, $limit);
                foreach ($olItems as $item) {
                    $results[] = $item;
                }
            } catch (\Throwable $e) {
                $errors[] = 'Open Library unavailable: ' . $e->getMessage();
            }
        }

        // Deduplicate near-identical matches (same ISBN or same normalized title + first author)
        $seen = [];
        $deduped = [];
        foreach ($results as $item) {
            $isbnKey = $item['isbn'] !== null ? 'isbn:' . preg_replace('/[^0-9X]/i', '', (string) $item['isbn']) : null;
            $titleAuthorKey = 'ta:' . mb_strtolower((string) $item['title'], 'UTF-8')
                . '|' . mb_strtolower((string) ($item['authors'][0] ?? ''), 'UTF-8');

            if (($isbnKey !== null && isset($seen[$isbnKey])) || isset($seen[$titleAuthorKey])) {
                // Keep richer item if duplicate has cover or description the earlier one lacked
                $existingIdx = $isbnKey !== null && isset($seen[$isbnKey]) ? $seen[$isbnKey] : $seen[$titleAuthorKey];
                $deduped[$existingIdx] = self::mergeRicherCandidate($deduped[$existingIdx], $item);
                continue;
            }

            $idx = count($deduped);
            if ($isbnKey !== null) {
                $seen[$isbnKey] = $idx;
            }
            $seen[$titleAuthorKey] = $idx;
            $deduped[] = $item;
        }

        return [
            'results' => array_slice($deduped, 0, $limit * 2),
            'errors' => $errors,
        ];
    }

    /**
     * Validates that a cover URL belongs strictly to the HTTPS allowlist (blocks SSRF/private IPs).
     */
    public static function isAllowedCoverUrl(string $url): bool
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 1000 || preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            return false;
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($scheme !== 'https' || $host === '') {
            return false;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            return false;
        }

        return in_array($host, self::ALLOWED_COVER_HOSTS, true);
    }

    /**
     * Safely downloads and validates a remote cover image from an allowlisted book metadata host.
     *
     * @return array{ok: bool, bytes?: string, mime?: string, ext?: string, error?: string}
     */
    public function fetchCoverImage(string $url, int $maxBytes): array
    {
        $url = self::upgradeCoverUrl($url);
        if (!self::isAllowedCoverUrl($url)) {
            return ['ok' => false, 'error' => 'Cover URL is not from an allowed metadata provider.'];
        }

        $currentUrl = $url;
        $resp = null;
        for ($hop = 0; $hop < 3; $hop++) {
            $resp = ($this->httpGet)($currentUrl, $maxBytes);
            $status = (int) ($resp['status'] ?? 0);
            if ($status >= 300 && $status < 400) {
                $location = trim((string) ($resp['headers']['location'] ?? ''));
                if ($location === '' || str_starts_with($location, '//')) {
                    return ['ok' => false, 'error' => 'Cover redirect was incomplete or unsafe.'];
                }
                if (str_starts_with($location, '/')) {
                    $p = parse_url($currentUrl);
                    $location = 'https://' . ($p['host'] ?? '') . $location;
                }
                $location = self::upgradeCoverUrl($location);
                if (!self::isAllowedCoverUrl($location)) {
                    return ['ok' => false, 'error' => 'Cover redirect pointed to a disallowed host.'];
                }
                $currentUrl = $location;
                continue;
            }
            break;
        }

        if ($resp === null || (int) ($resp['status'] ?? 0) !== 200) {
            return ['ok' => false, 'error' => 'Could not download remote cover image.'];
        }

        $bytes = (string) ($resp['body'] ?? '');
        if ($bytes === '') {
            return ['ok' => false, 'error' => 'Remote cover image was empty.'];
        }

        // Open Library returns a 1x1 transparent GIF (~43 bytes) when ?default=false is omitted or missing
        if (strlen($bytes) < 200) {
            return ['ok' => false, 'error' => 'Remote cover placeholder was too small.'];
        }

        $validation = FileValidator::validateCoverImage($bytes, $maxBytes);
        if (!$validation['ok']) {
            return ['ok' => false, 'error' => (string) ($validation['error'] ?? 'Invalid cover image.')];
        }

        return [
            'ok' => true,
            'bytes' => $bytes,
            'mime' => (string) $validation['mime'],
            'ext' => (string) $validation['ext'],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function searchGoogleBooks(string $query, int $limit): array
    {
        $isbnOnly = self::extractIsbnQuery($query);
        $qParam = $isbnOnly !== null ? 'isbn:' . $isbnOnly : $query;
        $url = 'https://www.googleapis.com/books/v1/volumes?q=' . rawurlencode($qParam) . '&maxResults=' . $limit;

        $resp = ($this->httpGet)($url, 2097152);
        if ((int) ($resp['status'] ?? 0) !== 200) {
            throw new \RuntimeException('HTTP ' . (int) ($resp['status'] ?? 0));
        }

        $decoded = json_decode((string) ($resp['body'] ?? ''), true);
        if (!is_array($decoded) || !isset($decoded['items']) || !is_array($decoded['items'])) {
            return [];
        }

        $out = [];
        foreach ($decoded['items'] as $rawItem) {
            if (!is_array($rawItem)) {
                continue;
            }
            $info = $rawItem['volumeInfo'] ?? null;
            if (!is_array($info)) {
                continue;
            }

            $title = self::cleanStr($info['title'] ?? null, 500);
            if ($title === null) {
                continue;
            }

            $authors = [];
            foreach ((array) ($info['authors'] ?? []) as $a) {
                $clean = self::cleanStr($a, 200);
                if ($clean !== null) {
                    $authors[] = $clean;
                }
            }

            $genres = [];
            foreach ((array) ($info['categories'] ?? []) as $cat) {
                if (!is_string($cat)) {
                    continue;
                }
                foreach (preg_split('/[\/,]+/', $cat) ?: [] as $part) {
                    $clean = self::cleanStr($part, 100);
                    if ($clean !== null && !in_array($clean, $genres, true)) {
                        $genres[] = $clean;
                    }
                }
            }
            $genres = array_slice($genres, 0, 5);

            $isbn = null;
            foreach ((array) ($info['industryIdentifiers'] ?? []) as $ident) {
                if (!is_array($ident)) {
                    continue;
                }
                $type = (string) ($ident['type'] ?? '');
                $val = self::cleanStr($ident['identifier'] ?? null, 32);
                if ($val === null) {
                    continue;
                }
                if ($type === 'ISBN_13') {
                    $isbn = $val;
                    break;
                }
                if ($type === 'ISBN_10' && $isbn === null) {
                    $isbn = $val;
                }
            }

            $coverUrl = null;
            $links = is_array($info['imageLinks'] ?? null) ? $info['imageLinks'] : [];
            foreach (['extraLarge', 'large', 'medium', 'thumbnail', 'smallThumbnail'] as $sizeKey) {
                if (!empty($links[$sizeKey]) && is_string($links[$sizeKey])) {
                    $candidate = self::upgradeCoverUrl($links[$sizeKey]);
                    if (self::isAllowedCoverUrl($candidate)) {
                        $coverUrl = $candidate;
                        break;
                    }
                }
            }

            $description = self::cleanDescription($info['description'] ?? null);

            $out[] = [
                'source' => 'Google Books',
                'source_key' => 'google',
                'title' => $title,
                'subtitle' => self::cleanStr($info['subtitle'] ?? null, 500),
                'authors' => $authors,
                'description' => $description,
                'publisher' => self::cleanStr($info['publisher'] ?? null, 255),
                'publication_date' => self::cleanStr($info['publishedDate'] ?? null, 32),
                'language' => self::cleanStr($info['language'] ?? null, 32),
                'isbn' => $isbn,
                'genres' => $genres,
                'cover_url' => $coverUrl,
            ];
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function searchOpenLibrary(string $query, int $limit): array
    {
        $isbnOnly = self::extractIsbnQuery($query);
        $param = $isbnOnly !== null ? 'isbn=' . rawurlencode($isbnOnly) : 'q=' . rawurlencode($query);
        $fields = 'title,subtitle,author_name,publisher,first_publish_year,isbn,language,subject,cover_i,first_sentence';
        $url = 'https://openlibrary.org/search.json?' . $param . '&limit=' . $limit . '&fields=' . rawurlencode($fields);

        $resp = ($this->httpGet)($url, 2097152);
        if ((int) ($resp['status'] ?? 0) !== 200) {
            throw new \RuntimeException('HTTP ' . (int) ($resp['status'] ?? 0));
        }

        $decoded = json_decode((string) ($resp['body'] ?? ''), true);
        if (!is_array($decoded) || !isset($decoded['docs']) || !is_array($decoded['docs'])) {
            return [];
        }

        $out = [];
        foreach ($decoded['docs'] as $doc) {
            if (!is_array($doc)) {
                continue;
            }
            $title = self::cleanStr($doc['title'] ?? null, 500);
            if ($title === null) {
                continue;
            }

            $authors = [];
            foreach (array_slice((array) ($doc['author_name'] ?? []), 0, 5) as $a) {
                $clean = self::cleanStr($a, 200);
                if ($clean !== null) {
                    $authors[] = $clean;
                }
            }

            $publisher = null;
            if (!empty($doc['publisher']) && is_array($doc['publisher'])) {
                $publisher = self::cleanStr($doc['publisher'][0] ?? null, 255);
            }

            $pubDate = null;
            if (isset($doc['first_publish_year']) && is_numeric($doc['first_publish_year'])) {
                $pubDate = (string) ((int) $doc['first_publish_year']);
            }

            $isbn = null;
            if (!empty($doc['isbn']) && is_array($doc['isbn'])) {
                foreach ($doc['isbn'] as $cand) {
                    if (is_string($cand) && strlen(preg_replace('/[^0-9X]/i', '', $cand) ?? '') === 13) {
                        $isbn = self::cleanStr($cand, 32);
                        break;
                    }
                }
                if ($isbn === null) {
                    $isbn = self::cleanStr($doc['isbn'][0] ?? null, 32);
                }
            }

            $language = null;
            if (!empty($doc['language']) && is_array($doc['language'])) {
                $language = self::normalizeLanguageCode((string) ($doc['language'][0] ?? ''));
            }

            $genres = [];
            foreach (array_slice((array) ($doc['subject'] ?? []), 0, 10) as $subj) {
                $clean = self::cleanStr($subj, 80);
                if ($clean !== null && !str_contains($clean, '--') && strlen($clean) <= 40 && !in_array($clean, $genres, true)) {
                    $genres[] = $clean;
                    if (count($genres) >= 4) {
                        break;
                    }
                }
            }

            $coverUrl = null;
            if (isset($doc['cover_i']) && is_numeric($doc['cover_i']) && (int) $doc['cover_i'] > 0) {
                $coverUrl = 'https://covers.openlibrary.org/b/id/' . (int) $doc['cover_i'] . '-L.jpg?default=false';
            }

            $description = null;
            if (!empty($doc['first_sentence'])) {
                if (is_array($doc['first_sentence'])) {
                    $description = self::cleanDescription($doc['first_sentence'][0] ?? null);
                } elseif (is_string($doc['first_sentence'])) {
                    $description = self::cleanDescription($doc['first_sentence']);
                }
            }

            $out[] = [
                'source' => 'Open Library',
                'source_key' => 'openlibrary',
                'title' => $title,
                'subtitle' => self::cleanStr($doc['subtitle'] ?? null, 500),
                'authors' => $authors,
                'description' => $description,
                'publisher' => $publisher,
                'publication_date' => $pubDate,
                'language' => $language,
                'isbn' => $isbn,
                'genres' => $genres,
                'cover_url' => $coverUrl,
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $incoming
     * @return array<string, mixed>
     */
    private static function mergeRicherCandidate(array $base, array $incoming): array
    {
        foreach (['subtitle', 'description', 'publisher', 'publication_date', 'language', 'isbn', 'cover_url'] as $field) {
            if (empty($base[$field]) && !empty($incoming[$field])) {
                $base[$field] = $incoming[$field];
            }
        }
        if (empty($base['authors']) && !empty($incoming['authors'])) {
            $base['authors'] = $incoming['authors'];
        }
        if (empty($base['genres']) && !empty($incoming['genres'])) {
            $base['genres'] = $incoming['genres'];
        }
        return $base;
    }

    private static function upgradeCoverUrl(string $url): string
    {
        $url = trim($url);
        if (str_starts_with($url, 'http://')) {
            $url = 'https://' . substr($url, 7);
        }
        // Remove Google Books edge=curl page-curl effect for a crisp flat cover
        $url = str_replace('&edge=curl', '', $url);
        return $url;
    }

    private static function extractIsbnQuery(string $query): ?string
    {
        $stripped = preg_replace('/[\s\-]/', '', $query) ?? '';
        if (preg_match('/^(?:97[89]\d{10}|\d{9}[\dXx])$/', $stripped) === 1) {
            return strtoupper($stripped);
        }
        return null;
    }

    private static function normalizeLanguageCode(string $raw): ?string
    {
        $code = strtolower(trim($raw));
        if ($code === '') {
            return null;
        }
        $map = [
            'eng' => 'en',
            'jpn' => 'ja',
            'fre' => 'fr',
            'fra' => 'fr',
            'ger' => 'de',
            'deu' => 'de',
            'spa' => 'es',
            'ita' => 'it',
            'por' => 'pt',
            'rus' => 'ru',
            'chi' => 'zh',
            'zho' => 'zh',
            'kor' => 'ko',
        ];
        return $map[$code] ?? mb_substr($code, 0, 16, 'UTF-8');
    }

    private static function cleanStr(mixed $val, int $maxLen): ?string
    {
        if (!is_string($val)) {
            return null;
        }
        $clean = trim(preg_replace('/\s+/u', ' ', $val) ?? '');
        if ($clean === '') {
            return null;
        }
        return mb_substr($clean, 0, $maxLen, 'UTF-8');
    }

    private static function cleanDescription(mixed $val): ?string
    {
        if (!is_string($val)) {
            return null;
        }
        $plain = html_entity_decode(strip_tags($val), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = trim(preg_replace('/\R{3,}/', "\n\n", $plain) ?? '');
        if ($plain === '') {
            return null;
        }
        return mb_substr($plain, 0, 8000, 'UTF-8');
    }

    /**
     * Zero-dependency HTTP GET using PHP streams (with curl fallback when available).
     * Never follows redirects automatically so caller can re-validate every hop against the allowlist.
     *
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private static function defaultHttpGet(string $url, int $maxBytes): array
    {
        // SSRF defense-in-depth: ensure target host resolves only to public IPv4/IPv6 addresses and pin IP in cURL
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $resolvedIps = $host !== '' ? self::resolvePublicIps($host) : [];
        if ($resolvedIps === []) {
            return ['status' => 0, 'body' => '', 'headers' => []];
        }

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) {
                return ['status' => 0, 'body' => '', 'headers' => []];
            }

            $headers = [];
            $body = '';
            $overflow = false;
            $port = (int) (parse_url($url, PHP_URL_PORT) ?: 443);
            $pinnedIp = $resolvedIps[0];
            $pinEntry = $host . ':' . $port . ':' . (str_contains($pinnedIp, ':') ? '[' . $pinnedIp . ']' : $pinnedIp);

            try {
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => false,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                    CURLOPT_RESOLVE => [$pinEntry],
                    CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
                    CURLOPT_CONNECTTIMEOUT => 5,
                    CURLOPT_USERAGENT => self::USER_AGENT,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                        $colon = strpos($line, ':');
                        if ($colon !== false) {
                            $name = strtolower(trim(substr($line, 0, $colon)));
                            $value = trim(substr($line, $colon + 1));
                            $headers[$name] = $value;
                        }
                        return strlen($line);
                    },
                    CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body, &$overflow, $maxBytes): int {
                        if (strlen($body) + strlen($chunk) > $maxBytes) {
                            $overflow = true;
                            return 0;
                        }
                        $body .= $chunk;
                        return strlen($chunk);
                    },
                ]);

                curl_exec($ch);
                $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            } finally {
                if (PHP_VERSION_ID < 80500) {
                    curl_close($ch);
                }
            }

            if ($overflow) {
                return ['status' => 413, 'body' => '', 'headers' => $headers];
            }

            return ['status' => $status, 'body' => $body, 'headers' => $headers];
        }

        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => self::TIMEOUT_SECONDS,
                'follow_location' => 0,
                'ignore_errors' => true,
                'header' => "User-Agent: " . self::USER_AGENT . "\r\nAccept: application/json, image/*\r\n",
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $stream = @fopen($url, 'rb', false, $ctx);
        if ($stream === false) {
            return ['status' => 0, 'body' => '', 'headers' => []];
        }

        $body = (string) stream_get_contents($stream, $maxBytes + 1);
        $meta = stream_get_meta_data($stream);
        fclose($stream);

        $rawHeaders = is_array($meta['wrapper_data'] ?? null) ? $meta['wrapper_data'] : [];
        $status = 0;
        $headers = [];
        foreach ($rawHeaders as $idx => $line) {
            if (!is_string($line)) {
                continue;
            }
            if ($idx === 0 && preg_match('/HTTP\/\S+\s+(\d{3})/', $line, $m) === 1) {
                $status = (int) $m[1];
                continue;
            }
            $colon = strpos($line, ':');
            if ($colon !== false) {
                $headers[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
            }
        }

        if (strlen($body) > $maxBytes) {
            return ['status' => 413, 'body' => '', 'headers' => $headers];
        }

        return ['status' => $status, 'body' => $body, 'headers' => $headers];
    }

    /**
     * Resolves IPv4 (A) and IPv6 (AAAA) records for `$host`, rejecting any private/reserved address.
     *
     * @return list<string> Validated public IPs, or empty list if resolution fails or any record is non-public
     */
    private static function resolvePublicIps(string $host): array
    {
        $ips = [];
        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $rec) {
                    if (isset($rec['ip']) && is_string($rec['ip'])) {
                        $ips[] = $rec['ip'];
                    } elseif (isset($rec['ipv6']) && is_string($rec['ipv6'])) {
                        $ips[] = $rec['ipv6'];
                    }
                }
            }
        }
        if ($ips === []) {
            $fallback = @gethostbynamel($host);
            if (is_array($fallback)) {
                $ips = $fallback;
            }
        }
        if ($ips === []) {
            return [];
        }

        $publicIps = [];
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return [];
            }
            $publicIps[] = $ip;
        }
        return $publicIps;
    }
}
