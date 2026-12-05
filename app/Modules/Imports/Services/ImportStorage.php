<?php

declare(strict_types=1);

namespace App\Modules\Imports\Services;

/**
 * Files behind an import, under storage/private/imports/<tenant>/ — outside
 * the web root and never served directly:
 *
 * - <uuid>.rows.json   parsed header + rows (the upload itself is discarded
 *                      once parsed, so customer data is kept only as long
 *                      as the import needs it)
 * - <uuid>.skipped.jsonl one line per skipped row: number, cells, reason
 */
final class ImportStorage
{
    public function __construct(private readonly string $directory) {}

    /** @param array{headers: list<string>, rows: list<list<string>>} $sheet */
    public function saveSheet(int $tenantId, string $uuid, array $sheet): void
    {
        $this->write($this->path($tenantId, $uuid, 'rows.json'), json_encode($sheet, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** @return array{headers: list<string>, rows: list<list<string>>} */
    public function loadSheet(int $tenantId, string $uuid): array
    {
        $path = $this->path($tenantId, $uuid, 'rows.json');
        $json = is_file($path) ? file_get_contents($path) : false;
        if ($json === false) {
            throw new \RuntimeException('The uploaded file is no longer available. Upload it again.');
        }
        $sheet = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($sheet) || !is_array($sheet['headers'] ?? null) || !is_array($sheet['rows'] ?? null)) {
            throw new \RuntimeException('The uploaded file is damaged. Upload it again.');
        }

        /** @var array{headers: list<string>, rows: list<list<string>>} $sheet */
        return $sheet;
    }

    /** @param list<string> $cells */
    public function appendSkipped(int $tenantId, string $uuid, int $rowNumber, array $cells, string $reason): void
    {
        $line = json_encode(['row' => $rowNumber, 'cells' => $cells, 'reason' => $reason], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
        $path = $this->path($tenantId, $uuid, 'skipped.jsonl');
        $this->ensureDirectory(dirname($path));
        if (file_put_contents($path, $line, FILE_APPEND | LOCK_EX) === false) {
            throw new \RuntimeException('Could not record a skipped row.');
        }
    }

    /** @return list<array{row: int, cells: list<string>, reason: string}> */
    public function skipped(int $tenantId, string $uuid): array
    {
        $path = $this->path($tenantId, $uuid, 'skipped.jsonl');
        if (!is_file($path)) {
            return [];
        }
        $rows = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $row = json_decode($line, true);
            if (is_array($row)) {
                /** @var array{row: int, cells: list<string>, reason: string} $row */
                $rows[] = $row;
            }
        }
        usort($rows, static fn(array $a, array $b): int => $a['row'] <=> $b['row']);

        return $rows;
    }

    /** The parsed rows are only needed until the import finishes. */
    public function deleteSheet(int $tenantId, string $uuid): void
    {
        $this->remove($this->path($tenantId, $uuid, 'rows.json'));
    }

    public function deleteAll(int $tenantId, string $uuid): void
    {
        $this->remove($this->path($tenantId, $uuid, 'rows.json'));
        $this->remove($this->path($tenantId, $uuid, 'skipped.jsonl'));
    }

    private function path(int $tenantId, string $uuid, string $suffix): string
    {
        if (preg_match('/^[0-9a-f-]{36}$/', $uuid) !== 1) {
            throw new \InvalidArgumentException('Invalid import id.');
        }

        return $this->directory . '/' . $tenantId . '/' . $uuid . '.' . $suffix;
    }

    private function write(string $path, string $content): void
    {
        $this->ensureDirectory(dirname($path));
        if (file_put_contents($path, $content, LOCK_EX) === false) {
            throw new \RuntimeException('Could not store the uploaded file.');
        }
    }

    private function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new \RuntimeException('Could not create the import folder.');
        }
    }

    private function remove(string $path): void
    {
        if (is_file($path)) {
            unlink($path);
        }
    }
}
