<?php namespace Seiger\sSeo\Support;

use InvalidArgumentException;
use Seiger\sMultisite\Models\sMultisite;

/** Derive robots destinations exclusively from the current server registry. @since 2.0.0 */
final class RobotsFiles
{
    /** Pair every editor with the bytes and version read from its target or fallback. @since 2.0.0 */
    public static function snapshot(): array
    {
        ManagerAccess::requireTab('robots');
        $writer = new SeoTextFileWriter();
        $sites = evo()->getConfig('check_sMultisite', false) ? sMultisite::all()->all() : [];
        $files = $seen = [];
        foreach ($sites ?: [null] as $site) {
            $key = $site === null ? null : SeoTextFileWriter::siteKey($site->key ?? null);
            $field = $key === null ? 'robots' : $key . '_robots';
            $root = $key === null ? EVO_BASE_PATH : EVO_STORAGE_PATH;
            $snapshot = $writer->snapshot($root, 'robots.txt', $key, EVO_BASE_PATH);
            $path = $snapshot['target'];
            $identity = PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
            if (isset($seen[$identity])) {
                throw new InvalidArgumentException('Duplicate robots destination.');
            }
            $seen[$identity] = true;
            $files[$field] = $snapshot + [
                'site' => $key,
                'root' => $root,
                'label' => $key === null ? evo()->getConfig('site_name', 'Current website')
                    : (trim((string) ($site->site_name ?? '')) ?: $key) . ' (' . $key . ')',
                'editor_id' => 'sseo_robots_' . $field,
            ];
        }
        return $files;
    }

    /**
     * Preflight the entire set, then recheck each version under its file lock.
     * Each file is replaced atomically. Earlier replacements survive a later I/O error.
     *
     * @since 2.0.0
     */
    public static function save(array $contents, mixed $versions): void
    {
        ManagerAccess::requireWrite('robots');
        $files = self::snapshot();
        if (array_diff_key($contents, $files) || array_diff_key($files, $contents)) {
            throw new InvalidArgumentException('Invalid robots fields.');
        }
        if (!is_array($versions) || count($versions) !== count($files)) {
            throw new SeoTextConflictException('Missing robots versions.');
        }
        foreach ($files as $field => $file) {
            if (!SeoTextFileWriter::accepts($contents[$field]) || trim($contents[$field]) === '') {
                throw new InvalidArgumentException('Invalid robots text.');
            }
            if (($versions[$field] ?? null) !== $file['version']) {
                throw new SeoTextConflictException('Stale robots editor.');
            }
        }

        $writer = new SeoTextFileWriter();
        $mode = evo()->getConfig('new_folder_permissions', '0755');
        foreach ($files as $field => $file) {
            $writer->writeIfVersion($file['root'], 'robots.txt', $contents[$field], $versions[$field], $file['site'], $mode, EVO_BASE_PATH);
        }
        evo()->clearCache('full');
    }
}
