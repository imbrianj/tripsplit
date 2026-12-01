<?php
declare(strict_types=1);

function escape_html(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect_to(string $path): never
{
    header('Location: ' . $path, true, 303);
    exit;
}

function public_page(string $title, string $content, bool $noReferrer = false): string
{
    $safeTitle = escape_html($title);
    $referrer = $noReferrer ? '<meta name="referrer" content="no-referrer">' : '';
    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . $referrer . '<title>' . $safeTitle . ' · TripSplit</title><link rel="stylesheet" href="/styles.css"></head><body>'
        . '<main class="page-content"><section class="content-section">' . $content . '</section></main></body></html>';
}
