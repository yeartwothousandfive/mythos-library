#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Generates the PWA / home-screen icons (Void Night tile + Mythos pointed arch,
 * Golden Ember four-point star, and layered Golden Ember / Ancient Copper open book)
 * with plain PHP + zlib (zero external dependencies).
 *
 * Usage: php bin/make-icons.php
 *
 * The artwork sits comfortably inside the central safe zone so the maskable icon crops cleanly.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Run from the command line.\n");
    exit(1);
}

/**
 * Samples a cubic Bezier curve into line-segment endpoints (excluding p0).
 *
 * @param array{0: float, 1: float} $p0
 * @param array{0: float, 1: float} $p1
 * @param array{0: float, 1: float} $p2
 * @param array{0: float, 1: float} $p3
 * @return list<array{0: float, 1: float}>
 */
function sampleCubic(array $p0, array $p1, array $p2, array $p3, int $steps = 18): array
{
    $pts = [];
    for ($i = 1; $i <= $steps; $i++) {
        $t = $i / $steps;
        $u = 1.0 - $t;
        $x = ($u ** 3) * $p0[0] + 3 * ($u ** 2) * $t * $p1[0] + 3 * $u * ($t ** 2) * $p2[0] + ($t ** 3) * $p3[0];
        $y = ($u ** 3) * $p0[1] + 3 * ($u ** 2) * $t * $p1[1] + 3 * $u * ($t ** 2) * $p2[1] + ($t ** 3) * $p3[1];
        $pts[] = [$x, $y];
    }
    return $pts;
}

/**
 * Builds a closed polygon from SVG-like M / L / C commands in 0..120 space.
 *
 * @param list<array<int, mixed>> $cmds
 * @return list<array{0: float, 1: float}>
 */
function buildPoly(array $cmds): array
{
    $pts = [];
    $cur = [0.0, 0.0];
    foreach ($cmds as $cmd) {
        $op = $cmd[0];
        if ($op === 'M' || $op === 'L') {
            $cur = [(float) $cmd[1], (float) $cmd[2]];
            $pts[] = $cur;
        } elseif ($op === 'C') {
            $seg = sampleCubic(
                $cur,
                [(float) $cmd[1], (float) $cmd[2]],
                [(float) $cmd[3], (float) $cmd[4]],
                [(float) $cmd[5], (float) $cmd[6]]
            );
            foreach ($seg as $p) {
                $pts[] = $p;
            }
            $cur = [(float) $cmd[5], (float) $cmd[6]];
        }
    }
    return $pts;
}

/**
 * Mirrors a polygon horizontally around x = 60.
 *
 * @param list<array{0: float, 1: float}> $poly
 * @return list<array{0: float, 1: float}>
 */
function mirrorPoly(array $poly): array
{
    $out = [];
    foreach ($poly as [$x, $y]) {
        $out[] = [120.0 - $x, $y];
    }
    return $out;
}

/**
 * Returns the Mythos emblem layers in 0..120 coordinates, back-to-front.
 *
 * @return list<array{poly: list<array{0: float, 1: float}>, top: array{0:int,1:int,2:int}, bottom: array{0:int,1:int,2:int}, y0: float, y1: float}>
 */
function emblemLayers(): array
{
    $tealTop = [52, 90, 102];     // Illuminated Mystic Teal
    $tealBot = [33, 59, 68];      // Mystic Teal (#25424B base)
    $tealInnerTop = [44, 77, 88];
    $tealInnerBot = [29, 53, 61];

    $goldTop = [235, 193, 134];   // Bright Golden Ember
    $goldBot = [202, 143, 80];    // Golden Ember (#D8A164)

    $copperTop = [176, 98, 66];   // Ancient Copper (#9F5437)
    $copperBot = [135, 66, 41];

    $deepCopperTop = [120, 61, 39];
    $deepCopperBot = [95, 46, 29];

    $leftArchOuter = buildPoly([
        ['M', 58.8, 14],
        ['C', 52, 24, 35, 28, 34, 48],
        ['L', 34, 74],
        ['L', 40, 73],
        ['L', 40, 48],
        ['C', 41, 34, 53, 30, 58.8, 22],
    ]);

    $leftLancetTop = buildPoly([
        ['M', 42.5, 40],
        ['C', 45, 36, 47.5, 34.5, 48.5, 34],
        ['L', 48.5, 43],
        ['C', 46.5, 43.2, 44.5, 44, 42.5, 45],
    ]);

    $leftLancetBot = buildPoly([
        ['M', 42.5, 47.5],
        ['C', 44.5, 46.5, 46.5, 45.8, 48.5, 45.5],
        ['L', 48.5, 72],
        ['L', 42.5, 73],
    ]);

    $star = buildPoly([
        ['M', 60, 25],
        ['C', 60.7, 39, 61.8, 46.2, 71.5, 47.5],
        ['C', 61.8, 48.8, 60.7, 54, 60, 85],
        ['C', 59.3, 54, 58.2, 48.8, 48.5, 47.5],
        ['C', 58.2, 46.2, 59.3, 39, 60, 25],
    ]);

    $bookTop = buildPoly([
        ['M', 60, 90],
        ['C', 52, 78, 39, 73, 25, 73],
        ['L', 21.5, 81],
        ['C', 37, 79.5, 51, 84.5, 60, 96],
        ['C', 69, 84.5, 83, 79.5, 98.5, 81],
        ['L', 95, 73],
        ['C', 81, 73, 68, 78, 60, 90],
    ]);

    $bookMid = buildPoly([
        ['M', 60, 98.5],
        ['C', 49, 87, 35, 82.5, 18, 85.5],
        ['L', 14, 93.5],
        ['C', 32, 88.5, 48, 91.5, 60, 102],
        ['C', 72, 91.5, 88, 88.5, 106, 93.5],
        ['L', 102, 85.5],
        ['C', 85, 82.5, 71, 87, 60, 98.5],
    ]);

    $bookBot = buildPoly([
        ['M', 60, 103.5],
        ['C', 48, 94, 33, 91.5, 19.5, 96.5],
        ['L', 24, 99.5],
        ['C', 36, 96.5, 49, 98.5, 60, 107.5],
        ['C', 71, 98.5, 84, 96.5, 96, 99.5],
        ['L', 100.5, 96.5],
        ['C', 87, 91.5, 72, 94, 60, 103.5],
    ]);

    return [
        ['poly' => $leftArchOuter, 'top' => $tealTop, 'bottom' => $tealBot, 'y0' => 14.0, 'y1' => 74.0],
        ['poly' => mirrorPoly($leftArchOuter), 'top' => $tealTop, 'bottom' => $tealBot, 'y0' => 14.0, 'y1' => 74.0],
        ['poly' => $leftLancetTop, 'top' => $tealInnerTop, 'bottom' => $tealInnerBot, 'y0' => 34.0, 'y1' => 73.0],
        ['poly' => $leftLancetBot, 'top' => $tealInnerTop, 'bottom' => $tealInnerBot, 'y0' => 34.0, 'y1' => 73.0],
        ['poly' => mirrorPoly($leftLancetTop), 'top' => $tealInnerTop, 'bottom' => $tealInnerBot, 'y0' => 34.0, 'y1' => 73.0],
        ['poly' => mirrorPoly($leftLancetBot), 'top' => $tealInnerTop, 'bottom' => $tealInnerBot, 'y0' => 34.0, 'y1' => 73.0],
        ['poly' => $star, 'top' => $goldTop, 'bottom' => $goldBot, 'y0' => 25.0, 'y1' => 85.0],
        ['poly' => $bookTop, 'top' => $goldTop, 'bottom' => $goldBot, 'y0' => 72.0, 'y1' => 96.0],
        ['poly' => $bookMid, 'top' => $copperTop, 'bottom' => $copperBot, 'y0' => 83.0, 'y1' => 102.0],
        ['poly' => $bookBot, 'top' => $deepCopperTop, 'bottom' => $deepCopperBot, 'y0' => 92.0, 'y1' => 108.0],
    ];
}

/**
 * Scanline-fills a single polygon with 3x3 supersampling onto an RGB float buffer.
 *
 * @param array<int, float> $rBuf
 * @param array<int, float> $gBuf
 * @param array<int, float> $bBuf
 * @param list<array{0: float, 1: float}> $poly
 * @param array{0: int, 1: int, 2: int} $topColor
 * @param array{0: int, 1: int, 2: int} $botColor
 */
function rasterizePolygon(
    array &$rBuf,
    array &$gBuf,
    array &$bBuf,
    int $size,
    array $poly,
    array $topColor,
    array $botColor,
    float $y0,
    float $y1,
    float $scale,
    float $offset
): void {
    $n = count($poly);
    if ($n < 3) {
        return;
    }

    $scaled = [];
    $minY = $size;
    $maxY = 0;
    for ($i = 0; $i < $n; $i++) {
        $px = $offset + $poly[$i][0] * $scale;
        $py = $offset + $poly[$i][1] * $scale;
        $scaled[] = [$px, $py];
        if ($py < $minY) {
            $minY = (int) floor($py);
        }
        if ($py > $maxY) {
            $maxY = (int) ceil($py);
        }
    }

    $minY = max(0, $minY - 1);
    $maxY = min($size - 1, $maxY + 1);

    $ss = 3;
    $invSS = 1.0 / $ss;
    $invSamples = 1.0 / ($ss * $ss);
    $y0Px = $offset + $y0 * $scale;
    $ySpan = max(1.0, ($y1 - $y0) * $scale);

    for ($py = $minY; $py <= $maxY; $py++) {
        $rowCov = [];
        for ($sy = 0; $sy < $ss; $sy++) {
            $scanY = $py + ($sy + 0.5) * $invSS;
            $xs = [];
            for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
                $yi = $scaled[$i][1];
                $yj = $scaled[$j][1];
                if (($yi <= $scanY && $yj > $scanY) || ($yj <= $scanY && $yi > $scanY)) {
                    $xi = $scaled[$i][0];
                    $xj = $scaled[$j][0];
                    $xs[] = $xi + ($scanY - $yi) / ($yj - $yi) * ($xj - $xi);
                }
            }
            if ($xs === []) {
                continue;
            }
            sort($xs, SORT_NUMERIC);
            $cnt = count($xs);
            for ($k = 0; $k + 1 < $cnt; $k += 2) {
                $xStart = max(0.0, $xs[$k]);
                $xEnd = min((float) $size, $xs[$k + 1]);
                if ($xEnd <= $xStart) {
                    continue;
                }
                $ix0 = (int) floor($xStart);
                $ix1 = min($size - 1, (int) floor($xEnd));
                for ($px = $ix0; $px <= $ix1; $px++) {
                    $left = max($xStart, (float) $px);
                    $right = min($xEnd, (float) ($px + 1));
                    $overlap = $right - $left;
                    if ($overlap > 0.0) {
                        $rowCov[$px] = ($rowCov[$px] ?? 0.0) + $overlap * $invSS;
                    }
                }
            }
        }

        if ($rowCov === []) {
            continue;
        }

        $mix = max(0.0, min(1.0, ($py + 0.5 - $y0Px) / $ySpan));
        $cr = $topColor[0] + ($botColor[0] - $topColor[0]) * $mix;
        $cg = $topColor[1] + ($botColor[1] - $topColor[1]) * $mix;
        $cb = $topColor[2] + ($botColor[2] - $topColor[2]) * $mix;

        $rowOff = $py * $size;
        foreach ($rowCov as $px => $cov) {
            $alpha = min(1.0, $cov);
            $idx = $rowOff + $px;
            $rBuf[$idx] = $rBuf[$idx] + ($cr - $rBuf[$idx]) * $alpha;
            $gBuf[$idx] = $gBuf[$idx] + ($cg - $gBuf[$idx]) * $alpha;
            $bBuf[$idx] = $bBuf[$idx] + ($cb - $bBuf[$idx]) * $alpha;
        }
    }
}

function renderIcon(int $size, bool $maskable = false): string
{
    // Void Night deep background gradient with subtle Mystic Teal zenith glow
    $bgTop = [22, 34, 42];     // Subtle lifted Void Night
    $bgBot = [12, 18, 23];     // Deep Void Night (#0C1217)
    $glow = [37, 66, 75];      // Mystic Teal (#25424B)

    $total = $size * $size;
    $rBuf = array_fill(0, $total, 0.0);
    $gBuf = array_fill(0, $total, 0.0);
    $bBuf = array_fill(0, $total, 0.0);

    $invSize = 1.0 / $size;
    for ($y = 0; $y < $size; $y++) {
        $ny = ($y + 0.5) * $invSize;
        $baseR = $bgTop[0] + ($bgBot[0] - $bgTop[0]) * $ny;
        $baseG = $bgTop[1] + ($bgBot[1] - $bgTop[1]) * $ny;
        $baseB = $bgTop[2] + ($bgBot[2] - $bgTop[2]) * $ny;
        $rowOff = $y * $size;

        for ($x = 0; $x < $size; $x++) {
            $nx = ($x + 0.5) * $invSize;
            $dx = $nx - 0.5;
            $dy = $ny - 0.42;
            $dist2 = $dx * $dx + $dy * $dy;
            $gStrength = max(0.0, 1.0 - $dist2 * 3.2) * 0.24;

            $idx = $rowOff + $x;
            $rBuf[$idx] = $baseR + ($glow[0] - $baseR) * $gStrength;
            $gBuf[$idx] = $baseG + ($glow[1] - $baseG) * $gStrength;
            $bBuf[$idx] = $baseB + ($glow[2] - $baseB) * $gStrength;
        }
    }

    // Keep emblem generously padded for maskable icons (central 72%) and balanced (84%) for standard tiles.
    $padFrac = $maskable ? 0.14 : 0.08;
    $drawSpan = $size * (1.0 - 2.0 * $padFrac);
    $scale = $drawSpan / 120.0;
    $offset = $size * $padFrac;

    foreach (emblemLayers() as $layer) {
        rasterizePolygon(
            $rBuf,
            $gBuf,
            $bBuf,
            $size,
            $layer['poly'],
            $layer['top'],
            $layer['bottom'],
            $layer['y0'],
            $layer['y1'],
            $scale,
            $offset
        );
    }

    $raw = '';
    for ($y = 0; $y < $size; $y++) {
        $raw .= "\x00";
        $rowOff = $y * $size;
        for ($x = 0; $x < $size; $x++) {
            $idx = $rowOff + $x;
            $raw .= chr(max(0, min(255, (int) round($rBuf[$idx]))))
                . chr(max(0, min(255, (int) round($gBuf[$idx]))))
                . chr(max(0, min(255, (int) round($bBuf[$idx]))));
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
    ['file' => 'icon-192.png', 'size' => 192, 'maskable' => false],
    ['file' => 'icon-512.png', 'size' => 512, 'maskable' => false],
    ['file' => 'icon-maskable-512.png', 'size' => 512, 'maskable' => true],
    ['file' => 'apple-touch-icon.png', 'size' => 180, 'maskable' => false],
];

foreach ($targets as $t) {
    $png = renderIcon($t['size'], $t['maskable']);
    file_put_contents($outDir . '/' . $t['file'], $png);
    echo "wrote public/icons/{$t['file']} ({$t['size']}x{$t['size']})\n";
}
