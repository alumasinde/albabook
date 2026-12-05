<?php

declare(strict_types=1);

namespace App\Modules\Imports\Repositories;

use App\Core\Database\Database;

/** import_jobs persistence. Every query is tenant-scoped except the scheduler's sweep. */
final class ImportJobRepository
{
    /** Columns safe to return to the dashboard. */
    private const COLUMNS = 'id, uuid, tenant_id, created_by_user_id, type, status, original_filename, file_format,
        headers, mapping, options, total_rows, processed_rows, created_count, updated_count, skipped_count,
        has_error_file, error_message, locked_until, started_at, finished_at, created_at';

    public function __construct(private readonly Database $db) {}

    /** @param array<string, mixed> $row */
    public function insert(array $row): int
    {
        $this->db->pdo()->prepare(
            'INSERT INTO import_jobs (uuid, tenant_id, created_by_user_id, type, status, original_filename, file_format, headers, total_rows)
             VALUES (:uuid, :tenant_id, :created_by_user_id, :type, :status, :original_filename, :file_format, :headers, :total_rows)',
        )->execute($row);

        return (int) $this->db->pdo()->lastInsertId();
    }

    /** @return array<string, mixed>|null */
    public function findByUuid(int $tenantId, string $uuid): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT ' . self::COLUMNS . ' FROM import_jobs WHERE tenant_id = :t AND uuid = :u');
        $stmt->execute(['t' => $tenantId, 'u' => $uuid]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|null */
    public function findById(int $jobId): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT ' . self::COLUMNS . ' FROM import_jobs WHERE id = :id');
        $stmt->execute(['id' => $jobId]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return list<array<string, mixed>> */
    public function recent(int $tenantId, int $limit = 20): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT ' . self::COLUMNS . ' FROM import_jobs WHERE tenant_id = :t ORDER BY created_at DESC, id DESC LIMIT ' . max(1, $limit),
        );
        $stmt->execute(['t' => $tenantId]);

        return array_values($stmt->fetchAll());
    }

    /**
     * @param list<string> $mapping column index => field key
     * @param array<string, mixed> $options
     */
    public function saveMapping(int $tenantId, int $jobId, array $mapping, array $options): void
    {
        $this->db->pdo()->prepare(
            "UPDATE import_jobs SET mapping = :m, options = :o, status = 'ready'
              WHERE tenant_id = :t AND id = :id AND status IN ('mapping', 'ready')",
        )->execute([
            'm' => json_encode($mapping, JSON_THROW_ON_ERROR),
            'o' => json_encode($options, JSON_THROW_ON_ERROR),
            't' => $tenantId,
            'id' => $jobId,
        ]);
    }

    public function queue(int $tenantId, int $jobId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "UPDATE import_jobs SET status = 'queued' WHERE tenant_id = :t AND id = :id AND status = 'ready'",
        );
        $stmt->execute(['t' => $tenantId, 'id' => $jobId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Take the processing lease. Only one runner (a browser tab or the
     * scheduler) holds it; a crashed runner's lease simply expires.
     */
    public function acquire(int $jobId, int $leaseSeconds): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "UPDATE import_jobs
                SET status = 'running', locked_until = UTC_TIMESTAMP() + INTERVAL :lease SECOND,
                    started_at = COALESCE(started_at, UTC_TIMESTAMP())
              WHERE id = :id AND status IN ('queued', 'running')
                AND (locked_until IS NULL OR locked_until < UTC_TIMESTAMP())",
        );
        $stmt->execute(['lease' => max(5, $leaseSeconds), 'id' => $jobId]);

        return $stmt->rowCount() > 0;
    }

    public function release(int $jobId): void
    {
        $this->db->pdo()->prepare('UPDATE import_jobs SET locked_until = NULL WHERE id = :id')->execute(['id' => $jobId]);
    }

    /** Progress after one row; runs in the same transaction as the row's write when there is one. */
    public function advance(int $jobId, int $processedRows, string $outcome, bool $hasErrors): void
    {
        $column = match ($outcome) {
            'created' => 'created_count',
            'updated' => 'updated_count',
            default => 'skipped_count',
        };
        $this->db->pdo()->prepare(
            "UPDATE import_jobs SET processed_rows = :p, {$column} = {$column} + 1,
                    has_error_file = has_error_file OR :e
              WHERE id = :id",
        )->execute(['p' => $processedRows, 'e' => $hasErrors ? 1 : 0, 'id' => $jobId]);
    }

    public function finish(int $jobId, string $status, ?string $message = null): void
    {
        $this->db->pdo()->prepare(
            'UPDATE import_jobs SET status = :s, error_message = :m, finished_at = UTC_TIMESTAMP(), locked_until = NULL
              WHERE id = :id',
        )->execute(['s' => $status, 'm' => $message !== null ? mb_substr($message, 0, 500) : null, 'id' => $jobId]);
    }

    public function cancel(int $tenantId, int $jobId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "UPDATE import_jobs SET status = 'cancelled', finished_at = UTC_TIMESTAMP(), locked_until = NULL
              WHERE tenant_id = :t AND id = :id AND status IN ('mapping', 'ready', 'queued', 'running')",
        );
        $stmt->execute(['t' => $tenantId, 'id' => $jobId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Jobs waiting for a runner: queued, or running with an expired lease
     * (the browser tab was closed).
     *
     * @return list<int>
     */
    public function pendingIds(int $limit): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT id FROM import_jobs
              WHERE status IN ('queued', 'running') AND (locked_until IS NULL OR locked_until < UTC_TIMESTAMP())
              ORDER BY id LIMIT " . max(1, $limit),
        );
        $stmt->execute();

        return array_values(array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)));
    }

    /**
     * Finished or abandoned jobs older than $days whose files can go.
     *
     * @return list<array{id: int, uuid: string, tenant_id: int}>
     */
    public function expiredFiles(int $days, int $limit = 200): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, uuid, tenant_id FROM import_jobs
              WHERE created_at < UTC_TIMESTAMP() - INTERVAL :d DAY
                AND (has_error_file = 1 OR status IN ('mapping', 'ready', 'cancelled', 'failed'))
              ORDER BY id LIMIT " . max(1, $limit),
        );
        $stmt->execute(['d' => max(1, $days)]);

        /** @var list<array{id: int, uuid: string, tenant_id: int}> */
        return array_values($stmt->fetchAll());
    }

    public function markFilesPurged(int $jobId): void
    {
        $this->db->pdo()->prepare(
            "UPDATE import_jobs SET has_error_file = 0,
                    status = IF(status IN ('mapping', 'ready'), 'cancelled', status)
              WHERE id = :id",
        )->execute(['id' => $jobId]);
    }
}
