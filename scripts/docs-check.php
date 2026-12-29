#!/usr/bin/env php
<?php

declare(strict_types=1);

// Validate only public guides. Local audit notes are outside the publication tree.
$docs = dirname(__DIR__) . '/docs';
$manifest = json_decode(file_get_contents($docs . '/docs.json'), true, 512, JSON_THROW_ON_ERROR);
$locales = ['uk', 'en', 'de', 'fr', 'pl'];
$pages = [
    'overview' => 'README.md',
    'user' => 'user-guide.md',
    'developer' => 'developer-guide.md',
    'reference' => 'reference.md',
];
$errors = [];
if (($manifest['package'] ?? null) !== 'seiger/sseo' || ($manifest['canonicalLocale'] ?? null) !== 'uk'
    || ($manifest['legacy'] ?? null) !== false
    || array_diff($locales, array_keys($manifest['locales'] ?? []))
    || array_diff(array_keys($manifest['locales'] ?? []), $locales)) {
    $errors[] = 'Unexpected package, branch or locale registry.';
}
foreach ($pages as $key => $page) {
    if (($manifest['entrypoints'][$key]['path'] ?? null) !== 'uk/' . $page) {
        $errors[] = "Invalid entrypoint: $key";
    }
}
foreach (['pages', 'i18n', 'ua', 'package.json', 'docusaurus.config.ts'] as $obsolete) {
    if (file_exists("$docs/$obsolete")) {
        $errors[] = "Unexpected legacy source: $obsolete";
    }
}
$files = ["$docs/README.md"];
foreach ($locales as $locale) {
    foreach ($pages as $page) {
        $files[] = "$docs/$locale/$page";
    }
}
$base = realpath($docs) . DIRECTORY_SEPARATOR;
foreach ($files as $file) {
    if (!is_file($file)) {
        $errors[] = "Missing $file";
        continue;
    }
    $text = file_get_contents($file);
    if (!preg_match('/^# .+/m', $text)) {
        $errors[] = "Missing title in $file";
    }
    if ($file !== "$docs/README.md") {
        $name = basename($file);
        preg_match_all('/^(#+) /m', $text, $sections);
        preg_match_all('/`([^`\r\n]+)`/', $text, $terms);
        preg_match_all('/```.*?```/s', $text, $examples);
        sort($terms[1]);
        $signature = [$sections[1], $terms[1], $examples[0]];
        $canonical[$name] ??= $signature;
        if ($signature !== $canonical[$name]) {
            $errors[] = "Sections, identifiers or code examples differ from uk/$name in $file";
        }
    }
    // Skip code examples such as a date format with optional fractional seconds.
    $prose = preg_replace('/```.*?```|`[^`\r\n]*`/s', '', $text);
    preg_match_all('~\[[^\]\n]*\]\(([^)\n]+)\)~', $prose, $links);
    foreach ($links[1] as $target) {
        if (preg_match('~^(?:https?://|mailto:|#)~i', $target)) {
            continue;
        }
        $path = realpath(dirname($file) . '/' . rawurldecode(strtok($target, '?#')));
        if (!$path || !is_file($path) || !str_starts_with($path, $base)) {
            $errors[] = "Broken local link in $file: $target";
        }
    }
}
if ($errors) {
    fwrite(STDERR, implode(PHP_EOL, $errors) . PHP_EOL);
    exit(1);
}
printf("sSeo docs OK (%d pages per locale, %d locales)\n", count($pages), count($locales));
