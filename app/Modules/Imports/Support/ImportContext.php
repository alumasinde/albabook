<?php

declare(strict_types=1);

namespace App\Modules\Imports\Support;

/**
 * Who is importing and how: tenant, the member's permissions and branch
 * scope, and the options chosen on the preview screen. Built from the job
 * row, so a batch run by the scheduler applies exactly what the owner saw.
 */
final readonly class ImportContext
{
    /**
     * @param list<int>|null $branchIds branches the member manages (null = all)
     * @param list<string> $permissions
     */
    public function __construct(
        public int $tenantId,
        public string $timezone,
        public string $currency,
        public ?int $userId,
        public ?array $branchIds,
        public array $permissions,
        public bool $updateDuplicates,
        public bool $allowOutsideHours,
    ) {}

    public function can(string $permission): bool
    {
        return in_array($permission, $this->permissions, true);
    }
}
