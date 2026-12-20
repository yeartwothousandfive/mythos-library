<?php

declare(strict_types=1);

namespace Mythos\Services;

use SimpleXMLElement;
use ZipArchive;

/**
 * Safely extracts book metadata and embedded cover images from EPUB, CBZ, and MOBI files.
 * Defends against XXE (LIBXML_NONET) and zip-bombs (checks entry uncompressed sizes first).
 */
final class BookExtractor
{
    private const MAX_XML_ENTRY_BYTES = 1048576; // 1 MB
    private const MAX_COVER_ENTRY_BYTES = 5242880; // 5 MB

    /**
     * Extracts metadata and optional cover image from a local temporary file.
     *
     * @return array{
     *   title: ?string,
     *   subtitle: ?string,
     *   authors: list<string>,
     *   series_name: ?string,
     *   series_volume: ?float,
     *   description: ?string,
     *   publisher: ?string,
     *   publication_date: ?string,
     *   language: ?string,
     *   isbn: ?string,
     *   genres: list<string>,
     *   cover_bytes: ?string,
     *   cover_mime: ?string,
     *   cover_ext: ?string
     * }
     */
    public static function extractFromFile(string $format, string $filePath): array
    {
        $format = strtolower($format);
        return match ($format) {
            'epub' => self::extractFromEpub($filePath),
            'cbz' => self::extractFromCbz($filePath),
            'mobi' => self::extractFromMobiFile($filePath),
            default => self::emptyResult(),
        };
    }

    /**
     * Fast metadata extraction from MOBI header bytes (no full file download needed).
     *
     * @return array<string, mixed>
     */
    public static function extractFromMobiHeader(string $headerBytes): array
    {
        $result = self::emptyResult();
        if (strlen($headerBytes) < 68) {
            return $result;
        }

        // PalmDB database name is bytes 0..31 (NUL-terminated)
        $rawName = substr($headerBytes, 0, 32);
        $nulPos = strpos($rawName, "\x00");
        if ($nulPos !== false) {
            $rawName = substr($rawName, 0, $nulPos);
        }
        $cleanName = self::cleanText(str_replace('_', ' ', $rawName), 500);
        if ($cleanName !== null) {
            $result['title'] = $cleanName;
        }

        // Attempt to read full MOBI title from Record 0 if present in buffer
        if (strlen($headerBytes) >= 86) {
            $numRecords = unpack('n', substr($headerBytes, 76, 2))[1] ?? 0;
            if ($numRecords > 0) {
                $rec0Offset = unpack('N', substr($headerBytes, 78, 4))[1] ?? 0;
                if ($rec0Offset > 0 && strlen($headerBytes) >= $rec0Offset + 96) {
                    $mobiMagic = substr($headerBytes, $rec0Offset + 16, 4);
                    if ($mobiMagic === 'MOBI') {
                        $fullNameOffset = unpack('N', substr($headerBytes, $rec0Offset + 84, 4))[1] ?? 0;
                        $fullNameLength = unpack('N', substr($headerBytes, $rec0Offset + 88, 4))[1] ?? 0;
                        if (
                            $fullNameOffset > 0
                            && $fullNameLength > 0
                            && $fullNameLength <= 512
                            && strlen($headerBytes) >= $rec0Offset + $fullNameOffset + $fullNameLength
                        ) {
                            $fullTitle = substr($headerBytes, $rec0Offset + $fullNameOffset, $fullNameLength);
                            $cleanFull = self::cleanText($fullTitle, 500);
                            if ($cleanFull !== null) {
                                $result['title'] = $cleanFull;
                            }
                        }
                    }
                }
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private static function extractFromMobiFile(string $filePath): array
    {
        $fp = @fopen($filePath, 'rb');
        if ($fp === false) {
            return self::emptyResult();
        }
        try {
            $header = fread($fp, 8192);
            return is_string($header) ? self::extractFromMobiHeader($header) : self::emptyResult();
        } finally {
            fclose($fp);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function extractFromEpub(string $filePath): array
    {
        $result = self::emptyResult();
        if (!class_exists(ZipArchive::class)) {
            return $result;
        }

        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            return $result;
        }

        try {
            $opfPath = self::findEpubOpfPath($zip);
            if ($opfPath === null) {
                return $result;
            }

            $opfXml = self::readZipEntrySafe($zip, $opfPath, self::MAX_XML_ENTRY_BYTES);
            if ($opfXml === null) {
                return $result;
            }

            $xml = self::parseXmlSafe($opfXml);
            if ($xml === null) {
                return $result;
            }

            $metadata = self::findChildByLocalName($xml, 'metadata');
            $coverMetaId = null;

            if ($metadata !== null) {
                $dc = $metadata->children('http://purl.org/dc/elements/1.1/');

                if (isset($dc->title) && count($dc->title) > 0) {
                    $result['title'] = self::cleanText((string) $dc->title[0], 500);
                    if (count($dc->title) > 1) {
                        $result['subtitle'] = self::cleanText((string) $dc->title[1], 500);
                    }
                }

                if (isset($dc->creator)) {
                    foreach ($dc->creator as $creator) {
                        $name = self::cleanText((string) $creator, 255);
                        if ($name !== null && !in_array($name, $result['authors'], true) && count($result['authors']) < 25) {
                            $result['authors'][] = $name;
                        }
                    }
                }

                if (isset($dc->description) && count($dc->description) > 0) {
                    $descRaw = strip_tags((string) $dc->description[0]);
                    $result['description'] = self::cleanText($descRaw, 10000);
                }

                if (isset($dc->publisher) && count($dc->publisher) > 0) {
                    $result['publisher'] = self::cleanText((string) $dc->publisher[0], 255);
                }

                if (isset($dc->date) && count($dc->date) > 0) {
                    $result['publication_date'] = self::cleanText((string) $dc->date[0], 32);
                }

                if (isset($dc->language) && count($dc->language) > 0) {
                    $result['language'] = self::cleanText((string) $dc->language[0], 32);
                }

                if (isset($dc->subject)) {
                    foreach ($dc->subject as $subject) {
                        $g = self::cleanText((string) $subject, 120);
                        if ($g !== null && !in_array($g, $result['genres'], true) && count($result['genres']) < 8) {
                            $result['genres'][] = $g;
                        }
                    }
                }

                if (isset($dc->identifier)) {
                    foreach ($dc->identifier as $ident) {
                        $val = trim((string) $ident);
                        $cleanedIsbn = preg_replace('/^urn:isbn:/i', '', $val) ?? $val;
                        $digits = preg_replace('/[^0-9Xx]/', '', $cleanedIsbn) ?? '';
                        if (strlen($digits) === 10 || strlen($digits) === 13) {
                            $result['isbn'] = mb_substr($cleanedIsbn, 0, 32, 'UTF-8');
                            break;
                        }
                    }
                }

                // EPUB 2 cover <meta name="cover" content="item-id" />
                foreach ($metadata->children() as $child) {
                    if (strtolower($child->getName()) === 'meta') {
                        $attrs = $child->attributes();
                        if (
                            isset($attrs['name'], $attrs['content'])
                            && strtolower((string) $attrs['name']) === 'cover'
                        ) {
                            $coverMetaId = trim((string) $attrs['content']);
                            break;
                        }
                    }
                }
            }

            // Locate cover image inside manifest
            $manifest = self::findChildByLocalName($xml, 'manifest');
            if ($manifest !== null) {
                $coverHref = self::findEpubCoverHref($manifest, $coverMetaId);
                if ($coverHref !== null) {
                    $opfDir = dirname($opfPath);
                    $resolvedPath = ($opfDir !== '' && $opfDir !== '.')
                        ? self::normalizeZipPath($opfDir . '/' . rawurldecode($coverHref))
                        : self::normalizeZipPath(rawurldecode($coverHref));

                    $coverBytes = self::readZipEntrySafe($zip, $resolvedPath, self::MAX_COVER_ENTRY_BYTES);
                    if ($coverBytes !== null) {
                        $validated = FileValidator::validateCoverImage($coverBytes, self::MAX_COVER_ENTRY_BYTES);
                        if ($validated['ok']) {
                            $result['cover_bytes'] = $coverBytes;
                            $result['cover_mime'] = $validated['mime'];
                            $result['cover_ext'] = $validated['ext'];
                        }
                    }
                }
            }
        } finally {
            $zip->close();
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private static function extractFromCbz(string $filePath): array
    {
        $result = self::emptyResult();
        if (!class_exists(ZipArchive::class)) {
            return $result;
        }

        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            return $result;
        }

        try {
            $imageEntries = [];
            $comicInfoEntry = null;
            $maxEntries = min($zip->numFiles, 10000);

            for ($i = 0; $i < $maxEntries; $i++) {
                $stat = $zip->statIndex($i);
                if (!is_array($stat) || empty($stat['name'])) {
                    continue;
                }
                $name = (string) $stat['name'];
                if (str_ends_with($name, '/') || str_contains($name, '__MACOSX/')) {
                    continue;
                }
                $base = basename($name);
                if (str_starts_with($base, '.')) {
                    continue;
                }

                if ($comicInfoEntry === null && strcasecmp($base, 'ComicInfo.xml') === 0) {
                    $comicInfoEntry = $name;
                    continue;
                }

                $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
                if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
                    $imageEntries[] = $name;
                }
            }

            // Parse optional ComicInfo.xml metadata
            if ($comicInfoEntry !== null) {
                $xmlStr = self::readZipEntrySafe($zip, $comicInfoEntry, self::MAX_XML_ENTRY_BYTES);
                $xml = $xmlStr !== null ? self::parseXmlSafe($xmlStr) : null;
                if ($xml !== null) {
                    $result['title'] = self::cleanText((string) ($xml->Title ?? ''), 500);
                    $result['series_name'] = self::cleanText((string) ($xml->Series ?? ''), 255);
                    $numStr = trim((string) ($xml->Number ?? ''));
                    if ($numStr !== '' && is_numeric($numStr)) {
                        $vol = (float) $numStr;
                        if (is_finite($vol) && $vol > 0 && $vol <= 999999.99) {
                            $result['series_volume'] = round($vol, 2);
                        }
                    }
                    $result['description'] = self::cleanText((string) ($xml->Summary ?? ''), 10000);
                    $result['publisher'] = self::cleanText((string) ($xml->Publisher ?? ''), 255);
                    $result['language'] = self::cleanText((string) ($xml->LanguageISO ?? ''), 32);

                    $year = trim((string) ($xml->Year ?? ''));
                    if ($year !== '') {
                        $result['publication_date'] = mb_substr($year, 0, 32, 'UTF-8');
                    }

                    $writerRaw = (string) ($xml->Writer ?? '');
                    if ($writerRaw !== '') {
                        foreach (explode(',', $writerRaw) as $w) {
                            $cleanW = self::cleanText($w, 255);
                            if ($cleanW !== null && !in_array($cleanW, $result['authors'], true) && count($result['authors']) < 25) {
                                $result['authors'][] = $cleanW;
                            }
                        }
                    }

                    $genreRaw = (string) ($xml->Genre ?? '');
                    if ($genreRaw !== '') {
                        foreach (explode(',', $genreRaw) as $g) {
                            $cleanG = self::cleanText($g, 120);
                            if ($cleanG !== null && !in_array($cleanG, $result['genres'], true) && count($result['genres']) < 12) {
                                $result['genres'][] = $cleanG;
                            }
                        }
                    }
                }
            }

            // Pick first naturally sorted page image as cover
            if ($imageEntries !== []) {
                usort($imageEntries, static fn (string $a, string $b): int => strnatcasecmp($a, $b));
                foreach (array_slice($imageEntries, 0, 5) as $candidate) {
                    $bytes = self::readZipEntrySafe($zip, $candidate, self::MAX_COVER_ENTRY_BYTES);
                    if ($bytes === null) {
                        continue;
                    }
                    $validated = FileValidator::validateCoverImage($bytes, self::MAX_COVER_ENTRY_BYTES);
                    if ($validated['ok']) {
                        $result['cover_bytes'] = $bytes;
                        $result['cover_mime'] = $validated['mime'];
                        $result['cover_ext'] = $validated['ext'];
                        break;
                    }
                }
            }
        } finally {
            $zip->close();
        }

        return $result;
    }

    private static function findEpubOpfPath(ZipArchive $zip): ?string
    {
        $containerXml = self::readZipEntrySafe($zip, 'META-INF/container.xml', self::MAX_XML_ENTRY_BYTES);
        if ($containerXml !== null) {
            $xml = self::parseXmlSafe($containerXml);
            if ($xml !== null) {
                $rootfiles = self::findChildByLocalName($xml, 'rootfiles');
                if ($rootfiles !== null) {
                    foreach ($rootfiles->children() as $rf) {
                        if (strtolower($rf->getName()) === 'rootfile') {
                            $attrs = $rf->attributes();
                            if (isset($attrs['full-path']) && trim((string) $attrs['full-path']) !== '') {
                                $normalized = self::normalizeZipPath(trim((string) $attrs['full-path']));
                                if ($normalized !== '') {
                                    return $normalized;
                                }
                            }
                        }
                    }
                }
            }
        }

        // Fallback: look for first .opf file in archive (bounded against zip-entry floods)
        $maxEntries = min($zip->numFiles, 10000);
        for ($i = 0; $i < $maxEntries; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (str_ends_with(strtolower($name), '.opf')) {
                return $name;
            }
        }

        return null;
    }

    private static function findEpubCoverHref(SimpleXMLElement $manifest, ?string $coverMetaId): ?string
    {
        $byId = null;
        $byHeuristic = null;

        foreach ($manifest->children() as $item) {
            if (strtolower($item->getName()) !== 'item') {
                continue;
            }
            $attrs = $item->attributes();
            $id = trim((string) ($attrs['id'] ?? ''));
            $href = trim((string) ($attrs['href'] ?? ''));
            $mediaType = strtolower(trim((string) ($attrs['media-type'] ?? '')));
            $properties = strtolower(trim((string) ($attrs['properties'] ?? '')));

            if ($href === '' || !str_starts_with($mediaType, 'image/') || str_contains($mediaType, 'svg')) {
                continue;
            }

            // Priority 1: EPUB 3 standard cover-image property
            if (preg_match('/\bcover-image\b/', $properties) === 1) {
                return $href;
            }

            // Priority 2: EPUB 2 <meta name="cover" content="id">
            if ($coverMetaId !== null && $coverMetaId !== '' && $id === $coverMetaId) {
                $byId = $href;
            }

            // Priority 3: Heuristic match on id or filename containing "cover"
            if ($byHeuristic === null && (stripos($id, 'cover') !== false || stripos(basename($href), 'cover') !== false)) {
                $byHeuristic = $href;
            }
        }

        return $byId ?? $byHeuristic;
    }

    private static function readZipEntrySafe(ZipArchive $zip, string $entryPath, int $maxBytes): ?string
    {
        $index = $zip->locateName($entryPath, ZipArchive::FL_NOCASE);
        if ($index === false) {
            return null;
        }
        $stat = $zip->statIndex($index);
        if (!is_array($stat)) {
            return null;
        }
        $declaredSize = (int) ($stat['size'] ?? 0);
        if ($declaredSize > $maxBytes) {
            return null;
        }

        // Stream with a hard byte cap rather than trusting the ZIP central-directory header size
        $actualName = (string) ($stat['name'] ?? $entryPath);
        $stream = $zip->getStream($actualName);
        if (is_resource($stream)) {
            try {
                $buffer = '';
                $remaining = $maxBytes + 1;
                while (!feof($stream) && $remaining > 0) {
                    $chunk = fread($stream, min(65536, $remaining));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $buffer .= $chunk;
                    $remaining -= strlen($chunk);
                }
                if ($buffer === '' || strlen($buffer) > $maxBytes) {
                    return null;
                }
                return $buffer;
            } finally {
                fclose($stream);
            }
        }

        $content = $zip->getFromIndex($index, $maxBytes + 1);
        if (!is_string($content) || $content === '' || strlen($content) > $maxBytes) {
            return null;
        }
        return $content;
    }

    private static function parseXmlSafe(string $xmlString): ?SimpleXMLElement
    {
        $prev = libxml_use_internal_errors(true);
        try {
            $el = simplexml_load_string($xmlString, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            return $el instanceof SimpleXMLElement ? $el : null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
    }

    private static function findChildByLocalName(SimpleXMLElement $parent, string $localName): ?SimpleXMLElement
    {
        $target = strtolower($localName);
        foreach ($parent->children() as $child) {
            if (strtolower($child->getName()) === $target) {
                return $child;
            }
        }
        // Also inspect default namespace children
        foreach ($parent->getNamespaces(false) as $nsUri) {
            foreach ($parent->children($nsUri) as $child) {
                if (strtolower($child->getName()) === $target) {
                    return $child;
                }
            }
        }
        return null;
    }

    private static function normalizeZipPath(string $path): string
    {
        $parts = explode('/', str_replace('\\', '/', $path));
        $stack = [];
        foreach ($parts as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($stack);
            } else {
                $stack[] = $part;
            }
        }
        return implode('/', $stack);
    }

    private static function cleanText(string $value, int $maxLength): ?string
    {
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', '', $value) ?? '';
        $value = preg_replace('/[ \t]+/', ' ', trim($value)) ?? trim($value);
        if ($value === '') {
            return null;
        }
        return mb_substr($value, 0, $maxLength, 'UTF-8');
    }

    /**
     * @return array<string, mixed>
     */
    private static function emptyResult(): array
    {
        return [
            'title' => null,
            'subtitle' => null,
            'authors' => [],
            'series_name' => null,
            'series_volume' => null,
            'description' => null,
            'publisher' => null,
            'publication_date' => null,
            'language' => null,
            'isbn' => null,
            'genres' => [],
            'cover_bytes' => null,
            'cover_mime' => null,
            'cover_ext' => null,
        ];
    }
}
