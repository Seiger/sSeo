<?php

// Standalone test worker: only an owned temp root and local native file operations.
require dirname(__DIR__) . '/bootstrap.php';

use Seiger\sSeo\Support\SitemapFileWriter;

$root = $argv[1];
$job = $argv[2];
if (!in_array($job, ['A', 'B'], true)) { throw new InvalidArgumentException('Unknown fixture job'); }
$writer = new class($root, $job) extends SitemapFileWriter {
    /** Bind only the parent test's disposable roots and publication barrier. @since 1.4.0 */
    public function __construct(private string $root, private string $job) { parent::__construct($root, $root . '/storage'); }

    /** Signal actual lock/rename boundaries without replacing their native implementation. @since 1.4.0 */
    protected function io(string $function, mixed ...$arguments): mixed
    {
        if ($function === 'flock') { file_put_contents($this->root . '/' . $this->job . '-lock-attempt', 'ready'); }
        if ($function === 'rename') {
            file_put_contents($this->root . '/' . $this->job . '-rename-ready', 'ready');
            $release = $this->root . '/release-' . $this->job;
            $deadline = hrtime(true) + 10_000_000_000;
            while (!is_file($release)) {
                if (hrtime(true) >= $deadline) { throw new RuntimeException('Publication barrier timed out'); }
                usleep(1000);
                clearstatcache(true, $release);
            }
        }
        $result = parent::io($function, ...$arguments);
        if ($function === 'flock' && $result) { file_put_contents($this->root . '/' . $this->job . '-lock-acquired', 'ready'); }
        return $result;
    }
};
$xml = '<?xml version="1.0"?><urlset><url><loc>' . str_repeat($job, 16384) . '</loc></url></urlset>';
$writer->publish($root . '/sitemap.xml', $xml);
fwrite(STDOUT, 'saved:' . $job);
