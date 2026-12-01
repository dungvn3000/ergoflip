<?php
/**
 * Shared <head> of every page: SEO tags, the built CSS (resources/css/app.css -> public/css/app.css).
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
    <script type="application/ld+json" {csp-script-nonce}><?= json_encode(['@context' => 'https://schema.org'] + $jsonld + ['author' => $author], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<?php endif ?>
    <!-- everything self-hosted and pinned (package-lock.json): no CDN can change what runs on a page that asks Nautilus to sign.
         Rebuild after changing classes in the views: npm run build -->
    <link rel="stylesheet" href="<?= base_url('css/app.css') ?>?v=<?= filemtime(FCPATH . 'css/app.css') ?>">
    <link rel="preload" href="<?= base_url('fonts/vt323-latin-400-normal.woff2') ?>" as="font" type="font/woff2" crossorigin>
