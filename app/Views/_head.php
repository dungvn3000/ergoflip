<?php
/**
 * Shared <head> of every page: SEO tags, CDN CSS, fonts, retro styles.
 * @var string      $title       page title
 * @var string      $description meta/OG description (~150 chars)
 * @var string      $path        route path, for the canonical URL ('' = home)
 * @var array|null  $jsonld      schema.org data, optional
 * Absolute URLs come from app.baseURL: set it to the real domain in production.
 */
$url = site_url($path);
$image = base_url('img/og-banner.jpg'); // 1200x630, the size X and Facebook show as a large card
$author = ['@type' => 'Person', 'name' => 'dungvn3000', 'url' => 'https://x.com/dungvn3000'];
?>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= esc($title) ?></title>
    <meta name="description" content="<?= esc($description) ?>">
    <link rel="canonical" href="<?= esc($url) ?>">
    <meta name="theme-color" content="#ece3ca">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="ErgoFlip">
    <meta property="og:title" content="<?= esc($title) ?>">
    <meta property="og:description" content="<?= esc($description) ?>">
    <meta property="og:url" content="<?= esc($url) ?>">
    <meta property="og:image" content="<?= esc($image) ?>">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="ErgoFlip: provably fair coin flip on Ergo, pixel-art gold coin with the Ergo sigma">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:creator" content="@dungvn3000">
    <meta name="twitter:title" content="<?= esc($title) ?>">
    <meta name="twitter:description" content="<?= esc($description) ?>">
    <meta name="twitter:image" content="<?= esc($image) ?>">
    <meta name="author" content="dungvn3000">
    <link rel="icon" type="image/png" href="<?= base_url('img/coin-head.png') ?>">
    <link rel="apple-touch-icon" href="<?= base_url('img/coin-head.png') ?>">
<?php if (! empty($jsonld)): ?>
    <script type="application/ld+json"><?= json_encode(['@context' => 'https://schema.org'] + $jsonld + ['author' => $author], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<?php endif ?>
    <!-- shortcut: CDN builds (Tailwind browser JIT, esm.sh), fine for a demo; bundle + build Tailwind for production -->
    <link href="https://cdn.jsdelivr.net/npm/daisyui@5" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/daisyui@5/themes.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <!-- VT323 has Vietnamese glyphs (body text); Press Start 2P has none, so it is only used for ASCII: titles, HEAD/TAIL, numbers -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Press+Start+2P&family=VT323&display=swap" rel="stylesheet">
    <style>
        [x-cloak] { display: none; }
        /* plain CSS, not @apply: the Tailwind CDN build does not know daisyUI's colors inside @apply. Unlayered, so it beats daisyUI's .btn */
        .font-pixel { font-family: "Press Start 2P", monospace; }
        .pixel-box { border-radius: 0; border: 4px solid var(--color-base-content); box-shadow: 6px 6px 0 0 var(--color-base-content); }
        .pixel-btn { border-radius: 0; border: 4px solid var(--color-base-content); font-family: "Press Start 2P", monospace; font-size: .75rem; box-shadow: 4px 4px 0 0 var(--color-base-content); }
        .pixel-btn:active:not(:disabled) { transform: translate(4px, 4px); box-shadow: none; }
        body { font-family: "VT323", monospace; font-size: 1.25rem; image-rendering: pixelated; }
        /* faint CRT scanlines over the page */
        body::after { content: ""; position: fixed; inset: 0; pointer-events: none; background: repeating-linear-gradient(to bottom, transparent 0 2px, rgb(0 0 0 / .035) 2px 4px); }
        .coin { width: 192px; height: 192px; /* 6 x the 32px sprite: even pixels */ transform-style: preserve-3d; transition: transform 1.6s cubic-bezier(.3,1.6,.5,1); }
        .coin > div { position: absolute; inset: 0; backface-visibility: hidden; }
        .coin .tail { transform: rotateY(180deg); }
        .spinning { animation: spin .5s steps(8) infinite; } /* stepped spin: sprite-like */
        @keyframes spin { to { transform: rotateY(360deg); } }
        .blink { animation: blink 1s steps(1) infinite; }
        @keyframes blink { 50% { opacity: 0; } }
    </style>
