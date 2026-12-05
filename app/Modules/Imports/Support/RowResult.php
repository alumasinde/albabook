<?php

declare(strict_types=1);

namespace App\Modules\Imports\Support;

/**
 * One checked spreadsheet row: the cleaned values ready to save, or the
 * reason it cannot be imported. $existingId is set when the row matches a
 * record already in AlbaBook (or an earlier row of the same file).
 */
final readonly class RowResult
{
    /** @param array<string, mixed> $data */
    public function __construct(
        public array $data = [],
        public ?string $error = null,
        public ?int $existingId = null,
        public ?string $duplicateOf = null,
    ) {}

    public static function invalid(string $reason): self
    {
        return new self(error: $reason);
    }

    public function isDuplicate(): bool
    {
        return $this->existingId !== null || $this->duplicateOf !== null;
    }
}
