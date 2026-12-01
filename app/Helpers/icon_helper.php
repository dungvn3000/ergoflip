<?php

// Inline Tabler icons (purchased license, https://tabler.io/icons) from app/Views/icons/<name>.svg: inline so they take the text color.
// Only the icons the pages use are copied there; add more from tabler-icons/svg/outline/.
if (! function_exists('icon')) {
    function icon(string $name, string $class = 'w-5 h-5'): string
    {
        static $cache = [];
        $svg = $cache[$name] ??= (string) file_get_contents(APPPATH . "Views/icons/$name.svg");
        // size comes from $class, not the file's width/height; decorative, so hidden from screen readers
        $svg = preg_replace('/\s(width|height)="24"/', '', $svg);
        return preg_replace('/class="[^"]*"/', 'class="inline-block shrink-0 ' . esc($class, 'attr') . '" aria-hidden="true"', $svg, 1);
    }
}

// URL of a file under public/ with its modification time as version: a deploy that changes the file changes the URL,
// so browsers and Cloudflare (which keep JS/CSS for hours) load the new code at once.
if (! function_exists('asset')) {
    function asset(string $path): string
    {
        return base_url($path) . '?v=' . (@filemtime(FCPATH . $path) ?: '0');
    }
}
