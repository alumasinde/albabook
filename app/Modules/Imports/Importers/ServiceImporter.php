<?php

declare(strict_types=1);

namespace App\Modules\Imports\Importers;

use App\Modules\Imports\Support\ImportContext;
use App\Modules\Imports\Support\ImportValues;
use App\Modules\Imports\Support\RowResult;
use App\Modules\Services\Repositories\ServiceRepository;
use App\Modules\Settings\Repositories\SettingsRepository;
use App\Shared\Support\UuidFactory;

/**
 * Services and prices. Matched to existing services by name; categories are
 * matched by name and created when new. Same rules as the Services form:
 * 5–600 minutes, a positive price, offered at one or more branches.
 */
final class ServiceImporter implements RowImporter
{
    /** @var array<string, array<string, mixed>> name key => services row */
    private array $services = [];
    /** @var array<string, int> category name key => id */
    private array $categories = [];
    /** @var array<string, int> branch name key => id (branches the member manages) */
    private array $branches = [];

    public function __construct(
        private readonly ServiceRepository $repo,
        private readonly SettingsRepository $settings,
        private readonly UuidFactory $uuids,
    ) {}

    public function ownsTransaction(): bool
    {
        return false;
    }

    public function permission(): string
    {
        return 'services.manage';
    }

    public function fields(): array
    {
        return [
            ['key' => 'name', 'label' => 'Service name', 'required' => true, 'hint' => '',
                'aliases' => ['name', 'service', 'service name', 'services', 'treatment', 'item', 'huduma', 'jina la huduma', 'product'], 'example' => 'Box braids'],
            ['key' => 'price', 'label' => 'Price', 'required' => true, 'hint' => '1500, "from 1500" or a range like 1500-2500.',
                'aliases' => ['price', 'prices', 'cost', 'amount', 'rate', 'charge', 'fee', 'fees', 'bei', 'gharama', 'kes', 'ksh'], 'example' => '2500'],
            ['key' => 'duration', 'label' => 'Duration', 'required' => true, 'hint' => 'Minutes (90) or hours (1h 30m).',
                'aliases' => ['duration', 'minutes', 'mins', 'time', 'length', 'muda', 'duration minutes', 'duration mins', 'time taken'], 'example' => '90'],
            ['key' => 'category', 'label' => 'Category', 'required' => false, 'hint' => 'New categories are created.',
                'aliases' => ['category', 'categories', 'group', 'type', 'section', 'department', 'aina', 'kundi'], 'example' => 'Hair'],
            ['key' => 'description', 'label' => 'Description', 'required' => false, 'hint' => '',
                'aliases' => ['description', 'details', 'about', 'maelezo'], 'example' => 'Includes wash and blow-dry'],
            ['key' => 'buffer_after', 'label' => 'Clean-up time after', 'required' => false, 'hint' => 'Minutes kept free after each visit.',
                'aliases' => ['buffer', 'buffer after', 'cleanup', 'clean up', 'break after', 'prep time'], 'example' => '10'],
            ['key' => 'online', 'label' => 'Bookable online', 'required' => false, 'hint' => 'Yes/No. Empty means yes.',
                'aliases' => ['online', 'bookable online', 'book online', 'show online', 'online booking'], 'example' => 'Yes'],
            ['key' => 'branches', 'label' => 'Branches', 'required' => false, 'hint' => 'Branch names separated by commas. Empty means all.',
                'aliases' => ['branch', 'branches', 'location', 'locations', 'tawi', 'matawi', 'outlet'], 'example' => ''],
        ];
    }

    public function begin(ImportContext $context): void
    {
        $this->services = [];
        foreach ($this->repo->importIndex($context->tenantId) as $row) {
            $this->services[ImportValues::key((string) $row['name'])] ??= $row;
        }
        $this->categories = [];
        foreach ($this->repo->categories($context->tenantId) as $category) {
            $this->categories[ImportValues::key((string) $category['name'])] = (int) $category['id'];
        }
        $this->branches = [];
        foreach ($this->repo->branches($context->tenantId) as $branch) {
            if ($context->branchIds === null || in_array((int) $branch['id'], $context->branchIds, true)) {
                $this->branches[ImportValues::key((string) $branch['name'])] = (int) $branch['id'];
            }
        }
    }

    public function check(array $values, ImportContext $context): RowResult
    {
        $name = trim($values['name'] ?? '');
        if ($name === '') {
            return RowResult::invalid('No service name');
        }
        if (mb_strlen($name) > 150) {
            return RowResult::invalid('Service name is longer than 150 characters');
        }
        $priceText = trim($values['price'] ?? '');
        $price = ImportValues::price($priceText);
        if ($price === null) {
            return RowResult::invalid($priceText === '' ? 'No price' : "Price \"{$priceText}\" is not understood");
        }
        $durationText = trim($values['duration'] ?? '');
        $duration = ImportValues::minutes($durationText);
        if ($duration === null) {
            return RowResult::invalid($durationText === '' ? 'No duration' : "Duration \"{$durationText}\" is not understood");
        }
        if ($duration < 5 || $duration > 600) {
            return RowResult::invalid('Duration must be between 5 and 600 minutes');
        }
        $bufferText = trim($values['buffer_after'] ?? '');
        $buffer = $bufferText === '' ? 0 : ImportValues::minutes($bufferText);
        if ($buffer === null || $buffer > 240) {
            return RowResult::invalid("Clean-up time \"{$bufferText}\" is not understood (0–240 minutes)");
        }
        $onlineText = trim($values['online'] ?? '');
        $online = $onlineText === '' ? true : ImportValues::bool($onlineText);
        if ($online === null) {
            return RowResult::invalid("Bookable online \"{$onlineText}\" should be Yes or No");
        }

        $branchIds = array_values($this->branches);
        $branchText = trim($values['branches'] ?? '');
        if ($branchText !== '') {
            $branchIds = [];
            foreach (ImportValues::list($branchText) as $branchName) {
                $id = $this->branches[ImportValues::key($branchName)] ?? null;
                if ($id === null) {
                    return RowResult::invalid("Unknown branch \"{$branchName}\"");
                }
                $branchIds[] = $id;
            }
        }
        if ($branchIds === []) {
            return RowResult::invalid('No branch you manage to offer it at');
        }

        $category = trim($values['category'] ?? '');
        if (mb_strlen($category) > 120) {
            return RowResult::invalid('Category is longer than 120 characters');
        }

        $existing = $this->services[ImportValues::key($name)] ?? null;

        return new RowResult(
            data: [
                'name' => $name,
                'price_type' => $price[0],
                'price_amount_minor' => $price[1],
                'min_amount_minor' => $price[2],
                'max_amount_minor' => $price[3],
                'duration_minutes' => $duration,
                'buffer_after_minutes' => $buffer,
                'is_bookable_online' => $online ? 1 : 0,
                'description' => trim($values['description'] ?? '') ?: null,
                'category' => $category,
                'branch_ids' => array_values(array_unique($branchIds)),
                'branches_given' => $branchText !== '',
            ],
            existingId: $existing !== null ? (int) $existing['id'] : null,
            duplicateOf: ImportValues::key($name),
        );
    }

    public function commit(RowResult $row, ImportContext $context): string
    {
        $data = $row->data;
        $categoryId = $this->categoryId((string) $data['category'], $context);
        $key = ImportValues::key((string) $data['name']);

        if ($row->existingId !== null) {
            $current = $this->services[$key] ?? null;
            if ($current === null) {
                throw new ImportRowException('The matching service no longer exists');
            }
            $update = [
                'service_category_id' => $categoryId ?? ($current['service_category_id'] !== null ? (int) $current['service_category_id'] : null),
                'name' => (string) $current['name'],
                'description' => $data['description'] ?? $current['description'],
                'duration_minutes' => $data['duration_minutes'],
                'buffer_before_minutes' => (int) $current['buffer_before_minutes'],
                'buffer_after_minutes' => $data['buffer_after_minutes'],
                'price_type' => $data['price_type'],
                'price_amount_minor' => $data['price_amount_minor'],
                'min_amount_minor' => $data['min_amount_minor'],
                'max_amount_minor' => $data['max_amount_minor'],
                'currency' => (string) $current['currency'],
                'is_active' => (int) $current['is_active'],
                'is_bookable_online' => $data['is_bookable_online'],
                'sort_position' => (int) $current['sort_position'],
            ];
            $this->repo->update($context->tenantId, $row->existingId, $update);
            if ($data['branches_given']) {
                $this->repo->syncBranches($context->tenantId, $row->existingId, $data['branch_ids']);
            }
            $this->services[$key] = ['id' => $row->existingId] + $update;

            return 'updated';
        }

        $insert = [
            'uuid' => $this->uuids->generate(),
            'tenant_id' => $context->tenantId,
            'service_category_id' => $categoryId,
            'name' => $data['name'],
            'description' => $data['description'],
            'duration_minutes' => $data['duration_minutes'],
            'buffer_before_minutes' => 0,
            'buffer_after_minutes' => $data['buffer_after_minutes'],
            'price_type' => $data['price_type'],
            'price_amount_minor' => $data['price_amount_minor'],
            'min_amount_minor' => $data['min_amount_minor'],
            'max_amount_minor' => $data['max_amount_minor'],
            'currency' => $context->currency,
            'is_active' => 1,
            'is_bookable_online' => $data['is_bookable_online'],
            'sort_position' => 0,
        ];
        $id = $this->repo->insert($insert);
        $this->repo->syncBranches($context->tenantId, $id, $data['branch_ids']);
        $this->services[$key] = ['id' => $id] + $insert;

        return 'created';
    }

    private function categoryId(string $name, ImportContext $context): ?int
    {
        if ($name === '') {
            return null;
        }
        $key = ImportValues::key($name);
        if (!isset($this->categories[$key])) {
            $this->categories[$key] = $this->settings->insertCategory([
                'uuid' => $this->uuids->generate(),
                'tenant_id' => $context->tenantId,
                'name' => $name,
                'sort_position' => count($this->categories),
            ]);
        }

        return $this->categories[$key];
    }
}
