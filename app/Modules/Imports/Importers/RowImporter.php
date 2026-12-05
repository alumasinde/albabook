<?php

declare(strict_types=1);

namespace App\Modules\Imports\Importers;

use App\Modules\Imports\Support\ImportContext;
use App\Modules\Imports\Support\RowResult;

/**
 * One importable record type. check() never writes; commit() saves one
 * checked row and returns 'created', 'updated' or 'skipped', or throws
 * ImportRowException with a reason the owner can act on.
 */
interface RowImporter
{
    /**
     * True when commit() runs its own transaction (appointments go through
     * ManualBookingService); otherwise the import wraps each row in one.
     */
    public function ownsTransaction(): bool;

    /** Permission the member needs to run this import. */
    public function permission(): string;

    /**
     * Fields the owner can map columns to.
     *
     * @return list<array{key: string, label: string, required: bool, hint: string, aliases: list<string>, example: string}>
     */
    public function fields(): array;

    /** Load lookups (existing records, names → ids) before checking rows. */
    public function begin(ImportContext $context): void;

    /** @param array<string, string> $values field key => cell text */
    public function check(array $values, ImportContext $context): RowResult;

    /** @return 'created'|'updated'|'skipped' */
    public function commit(RowResult $row, ImportContext $context): string;
}
