-- 031_import_jobs.sql
-- Spreadsheet imports (customers, services, staff, future appointments).
-- One row per uploaded file: the column mapping the owner confirmed, the
-- duplicate policy, progress counters and a lease so the browser and the
-- scheduler never process the same rows twice. The parsed rows and the
-- skipped-rows file live under storage/private/imports, never in the web root.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE import_jobs (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    uuid                CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    tenant_id           BIGINT UNSIGNED NOT NULL,
    created_by_user_id  BIGINT UNSIGNED NULL,

    type                ENUM('customers', 'services', 'staff', 'appointments') NOT NULL,
    status              ENUM('mapping', 'ready', 'queued', 'running', 'completed', 'failed', 'cancelled')
                            NOT NULL DEFAULT 'mapping',
    original_filename   VARCHAR(255) NOT NULL,
    file_format         ENUM('csv', 'xlsx') NOT NULL,

    headers             JSON NOT NULL,
    mapping             JSON NULL,       -- column index => field key
    options             JSON NULL,       -- duplicates: skip|update, …

    total_rows          INT UNSIGNED NOT NULL DEFAULT 0,
    processed_rows      INT UNSIGNED NOT NULL DEFAULT 0,
    created_count       INT UNSIGNED NOT NULL DEFAULT 0,
    updated_count       INT UNSIGNED NOT NULL DEFAULT 0,
    skipped_count       INT UNSIGNED NOT NULL DEFAULT 0,
    has_error_file      BOOLEAN NOT NULL DEFAULT FALSE,
    error_message       VARCHAR(500) NULL,

    locked_until        DATETIME NULL,   -- processing lease (browser or scheduler)
    started_at          DATETIME NULL,
    finished_at         DATETIME NULL,
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                            ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_import_jobs_uuid (uuid),
    UNIQUE KEY uq_import_jobs_tenant_id (tenant_id, id),
    KEY idx_import_jobs_tenant_created (tenant_id, created_at),
    KEY idx_import_jobs_pending (status, locked_until),
    CONSTRAINT fk_import_jobs_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants (id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_import_jobs_user
        FOREIGN KEY (created_by_user_id) REFERENCES users (id)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
