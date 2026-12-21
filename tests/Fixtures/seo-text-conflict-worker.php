<?php

require dirname(__DIR__) . '/bootstrap.php';

use Seiger\sSeo\Support\SeoTextConflictException;
use Seiger\sSeo\Support\SeoTextFileWriter;

// The parent owns the root and holds the real base lock until this child waits.
[$script, $root, $version, $mode] = $argv;
$writer = new class($root) extends SeoTextFileWriter {
    /** Bind only a parent-owned barrier path; no application starts. @since 1.4.0 */
    public function __construct(private string $root) {}
    /** Announce the native flock boundary, then execute the real blocking lock. @since 1.4.0 */
    protected function io(string $function, mixed ...$arguments): mixed
    {
        if ($function === 'flock') { file_put_contents($this->root . '/ready', 'waiting'); }
        return parent::io($function, ...$arguments);
    }
};
try {
    $writer->writeIfVersion($root . ($mode === 'site' ? '/storage' : '/base'), 'robots.txt', 'stale draft', $version, $mode === 'site' ? 'alpha' : null, null, $root . '/base');
    echo 'saved';
} catch (SeoTextConflictException) { echo 'conflict'; }
