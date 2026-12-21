<?php

declare(strict_types=1);

namespace Orchestra\Library\Download;

use RuntimeException;
use ZipArchive;

/**
 * Packs several files into one temporary zip archive.
 *
 * The files are stored without compression: sheet music (PDF, JPG, PNG) is compressed already, so
 * compressing it again would only cost time.
 */
final class ZipBundler
{
    private const PREFIX = 'orchestra-library-';

    /** Archives older than this were left behind by requests that ended early, e.g. were killed. */
    private const STALE_AFTER = 3600;

    /**
     * @param list<array{path: string, name: string}> $entries Files and their names inside the archive
     * @return string Path of the temporary archive; the caller deletes it
     */
    public function bundle(array $entries, string $temporaryDirectory): string
    {
        self::deleteStale($temporaryDirectory, \time() - self::STALE_AFTER);

        $archivePath = \tempnam($temporaryDirectory, self::PREFIX);
        if ($archivePath === false) {
            throw new RuntimeException('Could not create a temporary file.');
        }

        $zip = new ZipArchive();
        if ($zip->open($archivePath, ZipArchive::OVERWRITE) !== true) {
            \unlink($archivePath);
            throw new RuntimeException('Could not create the zip archive.');
        }

        $usedNames = [];
        foreach ($entries as $entry) {
            $name = self::uniqueName(self::sanitize($entry['name']), $usedNames);
            $usedNames[\mb_strtolower($name)] = true;
            $zip->addFile($entry['path'], $name);
            $zip->setCompressionName($name, ZipArchive::CM_STORE);
        }

        if (!$zip->close()) {
            \unlink($archivePath);
            throw new RuntimeException('Could not write the zip archive.');
        }

        return $archivePath;
    }

    /**
     * Deletes the archives modified before the given time. Only files with the prefix: the
     * temporary directory may be shared, and directories (e.g. the library's storage, if the
     * temporary directory is wp-content) are never touched.
     */
    public static function deleteStale(string $temporaryDirectory, int $before): void
    {
        $paths = \glob(\rtrim($temporaryDirectory, '/\\') . '/' . self::PREFIX . '*', GLOB_NOSORT);
        foreach ($paths === false ? [] : $paths as $path) {
            $modified = @\filemtime($path);
            if (\is_file($path) && !\is_link($path) && $modified !== false && $modified < $before) {
                @\unlink($path);
            }
        }
    }

    private static function sanitize(string $name): string
    {
        $name = \trim(\str_replace(['/', '\\', ':', '*', '?', '"', '<', '>', '|', "\0"], '-', $name));

        return $name === '' ? 'file' : $name;
    }

    /**
     * @param array<string, true> $usedNames lowercase names already in the archive
     */
    private static function uniqueName(string $name, array $usedNames): string
    {
        if (!isset($usedNames[\mb_strtolower($name)])) {
            return $name;
        }

        $extension = \pathinfo($name, PATHINFO_EXTENSION);
        $base = $extension === '' ? $name : \substr($name, 0, -\strlen($extension) - 1);
        $suffix = $extension === '' ? '' : '.' . $extension;

        for ($counter = 2;; $counter++) {
            $candidate = "{$base} ({$counter}){$suffix}";
            if (!isset($usedNames[\mb_strtolower($candidate)])) {
                return $candidate;
            }
        }
    }
}
