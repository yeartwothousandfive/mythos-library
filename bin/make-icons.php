#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Generates the PWA / home-screen icons (dark tile + gold "M" monogram) with plain PHP + zlib.
 * Usage: php bin/make-icons.php
 *
 * The artwork sits inside the central 70% of the canvas, so the same bitmap is safe as a maskable icon.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Run from the command line.\n");
    exit(1);
}

/**
 * @return array<int, array{0: float, 1: float}>
 */
function monogramSegments(): array
{
    // Normalized 0..1 coordinates of an "M": left stem, left diagonal, right diagonal, right stem.
    $left = 0.285;
    $right = 0.715;
    $top = 0.29;
    $bottom = 0.71;
    $midX = 0.5;
    $midY = 0.56;

    return [
        [[$left, $bottom], [$left, $top]],
        [[$left, $top], [$midX, $midY]],
        [[$midX, $midY], [$right, $top]],
        [[$right, $top], [$right, $bottom]],
    ];
}

function distToSegment(float $px, float $py, float $ax, float $ay, float $bx, float $by): float
{
    $abx = $bx - $ax;
    $aby = $by - $ay;
    $len2 = $abx * $abx + $aby * $aby;
    $t = $len2 > 0.0 ? (($px - $ax) * $abx + ($py - $ay) * $aby) / $len2 : 0.0;
    $t = max(0.0, min(1.0, $t));
    $cx = $ax + $t * $abx;
    $cy = $ay + $t * $aby;

    return sqrt(($px - $cx) ** 2 + ($py - $cy) ** 2);
}

function smoothCoverage(float $dist, float $radius, float $aa): float
{
    if ($dist <= $radius - $aa) {
        return 1.0;
    }
    if ($dist >= $radius + $aa) {
        return 0.0;
    }

    return ($radius + $aa - $dist) / (2 * $aa);
}

function renderIcon(int $size): string
{
    $segments = monogramSegments();
    $strokeRadius = 0.052;
    $aa = 1.0 / $size;

    // Colors (match the app's dark theme).
    $bgTop = [22, 25, 33];
    $bgBottom = [11, 13, 18];
    $gold = [200, 162, 106];
    $goldLight = [226, 196, 146];

    $raw = '';
    for ($y = 0; $y < $size; $y++) {
        $ny = ($y + 0.5) / $size;
        $raw .= "\x00"; // PNG filter type 0 for each scanline
        for ($x = 0; $x < $size; $x++) {
            $nx = ($x + 0.5) / $size;

            // Subtle vertical background gradient
            $r = $bgTop[0] + ($bgBottom[0] - $bgTop[0]) * $ny;
            $g = $bgTop[1] + ($bgBottom[1] - $bgTop[1]) * $ny;
            $b = $bgTop[2] + ($bgBottom[2] - $bgTop[2]) * $ny;

            $coverage = 0.0;
            foreach ($segments as [$a, $bPoint]) {
                $d = distToSegment($nx, $ny, $a[0], $a[1], $bPoint[0], $bPoint[1]);
                $coverage = max($coverage, smoothCoverage($d, $strokeRadius, $aa));
            }

            // Thin "shelf line" under the monogram
            $underlineDist = max(abs($nx - 0.5) - 0.215, 0.0);
            $underlineDy = abs($ny - 0.805) ;
            $underline = max(
                smoothCoverage(sqrt($underlineDist ** 2 + $underlineDy ** 2), 0.011, $aa),
                0.0
            );
            $coverage = max($coverage, $underline);

            if ($coverage > 0.0) {
                $mix = max(0.0, min(1.0, ($ny - 0.25) / 0.5));
                $cr = $goldLight[0] + ($gold[0] - $goldLight[0]) * $mix;
                $cg = $goldLight[1] + ($gold[1] - $goldLight[1]) * $mix;
                $cb = $goldLight[2] + ($gold[2] - $goldLight[2]) * $mix;
                $r = $r + ($cr - $r) * $coverage;
                $g = $g + ($cg - $g) * $coverage;
                $b = $b + ($cb - $b) * $coverage;
            }

            $raw .= chr((int) round($r)) . chr((int) round($g)) . chr((int) round($b));
        }
    }

    $chunk = static function (string $type, string $data): string {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    };

    return "\x89PNG\r\n\x1a\n"
        . $chunk('IHDR', pack('NNCCCCC', $size, $size, 8, 2, 0, 0, 0))
        . $chunk('IDAT', (string) gzcompress($raw, 9))
        . $chunk('IEND', '');
}

$outDir = dirname(__DIR__) . '/public/icons';
if (!is_dir($outDir) && !mkdir($outDir, 0755, true) && !is_dir($outDir)) {
    fwrite(STDERR, "Could not create {$outDir}\n");
    exit(1);
}

$targets = [
    'icon-192.png' => 192,
    'icon-512.png' => 512,
    'icon-maskable-512.png' => 512,
    'apple-touch-icon.png' => 180,
];

$cache = [];
foreach ($targets as $name => $size) {
    $cache[$size] ??= renderIcon($size);
    file_put_contents($outDir . '/' . $name, $cache[$size]);
    echo "wrote public/icons/{$name} ({$size}x{$size})\n";
}
