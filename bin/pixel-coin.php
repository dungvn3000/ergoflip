<?php
// Draws the two coin faces as 32x32 pixel art and saves them scaled up (nearest neighbour, so pixels stay crisp):
// public/img/coin-head.png (Ergo Σ) and public/img/coin-tail.png ("ERG"). Run: php bin/pixel-coin.php
const N = 32, SCALE = 16;

$pal = [
    'outline' => [59, 31, 5],
    'rimHi'   => [255, 226, 138],
    'rim'     => [214, 150, 30],
    'rimLo'   => [150, 92, 14],
    'faceHi'  => [255, 214, 92],
    'face'    => [242, 182, 50],
    'faceLo'  => [222, 156, 36],
    'groove'  => [168, 103, 15],
    'ink'     => [122, 70, 10],     // embossed symbol shadow
    'glyph'   => [255, 236, 170],   // embossed symbol top
];

$SIGMA = [
    '##########',
    '##########',
    '###.......',
    '.###......',
    '..###.....',
    '...###....',
    '...###....',
    '..###.....',
    '.###......',
    '###.......',
    '##########',
    '##########',
];
// 5x8 letters, joined with a 2px gap
$LETTERS = [
    'E' => ['#####', '#####', '##...', '####.', '####.', '##...', '#####', '#####'],
    'R' => ['####.', '#####', '##.##', '#####', '####.', '##.#.', '##.##', '##.##'],
    'G' => ['.####', '#####', '##...', '##.##', '##.##', '##.##', '#####', '.###.'],
];
$ERG = array_map(fn ($row) => implode('..', array_column($LETTERS, $row)), range(0, 7));

function face(array $pal, array $glyph, bool $emboss): GdImage
{
    $im = imagecreatetruecolor(N, N);
    imagesavealpha($im, true);
    imagealphablending($im, false);
    imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
    $c = [];
    foreach ($pal as $k => [$r, $g, $b]) $c[$k] = imagecolorallocate($im, $r, $g, $b);

    // regions from a pixel mask, so outline and groove are unbroken 1px rings (no gaps on the diagonals)
    $o = (N - 1) / 2;
    $dist = fn ($x, $y) => hypot($x - $o, $y - $o);
    $in = fn ($x, $y, $r) => $x >= 0 && $y >= 0 && $x < N && $y < N && $dist($x, $y) <= $r;
    $edge = fn ($x, $y, $r) => $in($x, $y, $r) && (! $in($x - 1, $y, $r) || ! $in($x + 1, $y, $r) || ! $in($x, $y - 1, $r) || ! $in($x, $y + 1, $r));
    $light = fn ($x, $y) => (($o - $x) + ($o - $y)) / max($dist($x, $y), 1); // >0 toward the top-left light
    for ($y = 0; $y < N; $y++) for ($x = 0; $x < N; $x++) {
        if (! $in($x, $y, 15.3)) continue;
        $l = $light($x, $y);
        $k = match (true) {
            $edge($x, $y, 15.3)                 => 'outline',
            ! $in($x, $y, 12.4)                 => $l > 0.35 ? 'rimHi' : ($l < -0.35 ? 'rimLo' : 'rim'),
            $edge($x, $y, 12.4)                 => 'groove',
            ! $in($x, $y, 10.6) && $l > 0.4     => 'faceHi',
            ! $in($x, $y, 10.6) && $l < -0.4    => 'faceLo',
            default                             => 'face',
        };
        imagesetpixel($im, $x, $y, $c[$k]);
    }
    // embossed: dark copy one pixel down-right, light copy on top. Stamped (flat dark) for glyphs with 1px counters,
    // which the emboss shadow would fill (R, G)
    $h = count($glyph); $w = strlen($glyph[0]);
    $gx = intdiv(N - $w, 2); $gy = intdiv(N - $h, 2);
    foreach ($emboss ? [['ink', 1], ['glyph', 0]] : [['ink', 0]] as [$k, $off]) {
        foreach ($glyph as $row => $line) for ($col = 0; $col < $w; $col++) {
            if ($line[$col] === '#') imagesetpixel($im, $gx + $col + $off, $gy + $row + $off, $c[$k]);
        }
    }
    return $im;
}

$out = dirname(__DIR__) . '/public/img';
foreach (['head' => face($pal, $SIGMA, true), 'tail' => face($pal, $ERG, false)] as $name => $im) {
    $big = imagescale($im, N * SCALE, N * SCALE, IMG_NEAREST_NEIGHBOUR);
    imagesavealpha($big, true);
    imagepng($big, "$out/coin-$name.png", 9);
    printf("%s: %s (%d bytes)\n", $name, "$out/coin-$name.png", filesize("$out/coin-$name.png"));
}
