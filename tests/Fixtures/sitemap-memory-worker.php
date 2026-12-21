<?php

require dirname(__DIR__) . '/bootstrap.php';

use Seiger\sSeo\Support\SitemapDocument;
use Seiger\sSeo\Support\SitemapFileWriter;

// Standalone owned spool only: no CMS, DB, application, HTTP or full XML string.
$document = new SitemapDocument([], true);
$root = sys_get_temp_dir() . '/sseo-memory-' . bin2hex(random_bytes(12));
mkdir($root, 0700);
try {
    for ($index = 0; $index < 2000; $index++) {
        $loc = 'https://example.test/' . $index . '?x=' . str_repeat('&', 3000);
        $document->add($loc, $loc, ['changefreq' => 'weekly']);
    }
    $bytes = 0; $urls = 0;
    foreach ($document->chunks() as $chunk) {
        $bytes += strlen($chunk);
        if (str_starts_with($chunk, '    <url>')) { $urls++; }
    }
    (new SitemapFileWriter($root, $root))->publishDocument($root . '/sitemap.xml', $document);
    if (filesize($root . '/sitemap.xml') !== $bytes) { throw new RuntimeException('Incomplete streamed publication'); }
    echo json_encode(['bytes' => $bytes, 'peak' => memory_get_peak_usage(true), 'urls' => $urls], JSON_THROW_ON_ERROR);
} finally {
    $document->close();
    foreach (glob($root . '/*') as $file) { unlink($file); }
    foreach (glob($root . '/.*.tmp') as $file) { unlink($file); }
    rmdir($root);
}
