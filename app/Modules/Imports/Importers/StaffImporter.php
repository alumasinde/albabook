<?php

declare(strict_types=1);

namespace App\Modules\Imports\Importers;

use App\Modules\Billing\Services\FeatureGate;
use App\Modules\Imports\Support\ImportContext;
use App\Modules\Imports\Support\ImportValues;
use App\Modules\Imports\Support\RowResult;
use App\Modules\Staff\Repositories\StaffRepository;
use App\Shared\Support\UuidFactory;
use App\Shared\Validation\PhoneNumber;

/**
 * Staff members. Matched to existing staff by phone, e-mail, then full name.
 * New staff work their branch's business hours, so they are bookable at once;
 * owners refine schedules on the Staff page. The plan's staff limit applies.
 */
final class StaffImporter implements RowImporter
{
    /** @var array<string, int> phone / email / name key => staff id */
    private array $byKey = [];
    /** @var array<int, array<string, mixed>> */
    private array $rows = [];
    /** @var array<string, int> */
    private array $services = [];
    /** @var array<string, int> */
    private array $branches = [];

    public function __construct(
        private readonly StaffRepository $staff,
        private readonly FeatureGate $features,
        private readonly UuidFactory $uuids,
    ) {}

    public function ownsTransaction(): bool
    {
        return false;
    }

    public function permission(): string
    {
        return 'staff.manage';
    }

    public function fields(): array
    {
        return [
            ['key' => 'full_name', 'label' => 'Full name', 'required' => false, 'hint' => 'Or map first and last name separately.',
                'aliases' => ['name', 'full name', 'staff', 'staff name', 'employee', 'employee name', 'stylist', 'therapist', 'jina', 'mfanyakazi', 'jina kamili'], 'example' => 'Amina Otieno'],
            ['key' => 'first_name', 'label' => 'First name', 'required' => false, 'hint' => '',
                'aliases' => ['first name', 'firstname', 'given name', 'jina la kwanza'], 'example' => 'Amina'],
            ['key' => 'last_name', 'label' => 'Last name', 'required' => false, 'hint' => '',
                'aliases' => ['last name', 'lastname', 'surname', 'jina la mwisho'], 'example' => 'Otieno'],
            ['key' => 'display_name', 'label' => 'Name shown to customers', 'required' => false, 'hint' => 'Defaults to "Amina O."',
                'aliases' => ['display name', 'nickname', 'public name', 'known as'], 'example' => 'Amina O.'],
            ['key' => 'phone', 'label' => 'Phone', 'required' => false, 'hint' => '',
                'aliases' => ['phone', 'phone no', 'phone number', 'mobile', 'cell', 'tel', 'telephone', 'contact', 'simu', 'namba ya simu'], 'example' => '0722 000 111'],
            ['key' => 'email', 'label' => 'Email', 'required' => false, 'hint' => '',
                'aliases' => ['email', 'e mail', 'email address', 'barua pepe'], 'example' => 'amina@example.com'],
            ['key' => 'services', 'label' => 'Services they do', 'required' => false, 'hint' => 'Service names separated by commas. Import services first.',
                'aliases' => ['services', 'service', 'skills', 'treatments', 'huduma'], 'example' => 'Box braids, Wash and set'],
            ['key' => 'branches', 'label' => 'Branches', 'required' => false, 'hint' => 'Branch names separated by commas. Empty means all.',
                'aliases' => ['branch', 'branches', 'location', 'tawi', 'outlet'], 'example' => ''],
            ['key' => 'online', 'label' => 'Bookable online', 'required' => false, 'hint' => 'Yes/No. Empty means yes.',
                'aliases' => ['online', 'bookable online', 'book online', 'online booking'], 'example' => 'Yes'],
        ];
    }

    public function begin(ImportContext $context): void
    {
        $this->byKey = [];
        $this->rows = [];
        foreach ($this->staff->importIndex($context->tenantId) as $row) {
            $id = (int) $row['id'];
            $this->rows[$id] = $row;
            $this->index($id, $row['phone_e164'], $row['email'], (string) $row['first_name'] . ' ' . (string) $row['last_name']);
        }
        $this->services = [];
        foreach ($this->staff->services($context->tenantId) as $service) {
            $this->services[ImportValues::key((string) $service['name'])] = (int) $service['id'];
        }
        $this->branches = [];
        foreach ($this->staff->branches($context->tenantId) as $branch) {
            if ($context->branchIds === null || in_array((int) $branch['id'], $context->branchIds, true)) {
                $this->branches[ImportValues::key((string) $branch['name'])] = (int) $branch['id'];
            }
        }
    }

    public function check(array $values, ImportContext $context): RowResult
    {
        $first = trim($values['first_name'] ?? '');
        $last = trim($values['last_name'] ?? '');
        $full = trim($values['full_name'] ?? '');
        if ($first === '' && $last === '' && $full !== '') {
            [$first, $last] = ImportValues::splitName($full);
        }
        if ($first === '') {
            return RowResult::invalid('No name');
        }
        if (mb_strlen($first) > 100 || mb_strlen($last) > 100) {
            return RowResult::invalid('Name is longer than 100 characters');
        }
        $display = trim($values['display_name'] ?? '');
        if ($display === '') {
            $display = $last !== '' ? $first . ' ' . mb_strtoupper(mb_substr($last, 0, 1)) . '.' : $first;
        }
        if (mb_strlen($display) > 150) {
            return RowResult::invalid('Display name is longer than 150 characters');
        }

        $rawPhone = trim($values['phone'] ?? '');
        $phone = $rawPhone === '' ? null : PhoneNumber::normalise($rawPhone);
        if ($rawPhone !== '' && $phone === null) {
            return RowResult::invalid("Phone \"{$rawPhone}\" is not a valid number");
        }
        $rawEmail = trim($values['email'] ?? '');
        $email = $rawEmail === '' ? null : strtolower($rawEmail);
        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return RowResult::invalid("Email \"{$rawEmail}\" is not valid");
        }

        $serviceText = trim($values['services'] ?? '');
        $serviceIds = [];
        foreach (ImportValues::list($serviceText) as $serviceName) {
            $id = $this->services[ImportValues::key($serviceName)] ?? null;
            if ($id === null) {
                return RowResult::invalid("Unknown service \"{$serviceName}\" — import or add it first");
            }
            $serviceIds[] = $id;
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
            return RowResult::invalid('No branch you manage to assign them to');
        }

        $onlineText = trim($values['online'] ?? '');
        $online = $onlineText === '' ? true : ImportValues::bool($onlineText);
        if ($online === null) {
            return RowResult::invalid("Bookable online \"{$onlineText}\" should be Yes or No");
        }

        $nameKey = ImportValues::key($first . ' ' . $last);
        $existing = ($phone !== null ? ($this->byKey[$phone] ?? null) : null)
            ?? ($email !== null ? ($this->byKey[$email] ?? null) : null)
            ?? ($this->byKey['name:' . $nameKey] ?? null);

        return new RowResult(
            data: [
                'first_name' => $first, 'last_name' => $last, 'display_name' => $display,
                'phone_e164' => $phone, 'email' => $email, 'is_bookable_online' => $online ? 1 : 0,
                'service_ids' => array_values(array_unique($serviceIds)), 'services_given' => $serviceText !== '',
                'branch_ids' => array_values(array_unique($branchIds)), 'branches_given' => $branchText !== '',
            ],
            existingId: $existing,
            duplicateOf: $phone ?? $email ?? $nameKey,
        );
    }

    public function commit(RowResult $row, ImportContext $context): string
    {
        $data = $row->data;

        if ($row->existingId !== null) {
            $current = $this->rows[$row->existingId] ?? null;
            if ($current === null) {
                throw new ImportRowException('The matching staff member no longer exists');
            }
            $update = [
                'tenant_user_id' => $current['tenant_user_id'] !== null ? (int) $current['tenant_user_id'] : null,
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'] !== '' ? $data['last_name'] : (string) $current['last_name'],
                'display_name' => $data['display_name'],
                'email' => $data['email'] ?? $current['email'],
                'phone_e164' => $data['phone_e164'] ?? $current['phone_e164'],
                'bio' => $current['bio'],
                'commission_pct' => $current['commission_pct'],
                'booking_priority' => (int) $current['booking_priority'],
                'is_bookable_online' => $data['is_bookable_online'],
                'status' => (string) $current['status'],
            ];
            $this->staff->update($context->tenantId, $row->existingId, $update);
            if ($data['branches_given']) {
                $this->staff->syncBranches($context->tenantId, $row->existingId, $data['branch_ids']);
                $this->staff->copyBusinessHours($context->tenantId, $row->existingId, $data['branch_ids']);
            }
            if ($data['services_given']) {
                $this->staff->syncServices($context->tenantId, $row->existingId, $data['service_ids']);
            }
            $this->rows[$row->existingId] = $update + $current;
            $this->index($row->existingId, $update['phone_e164'], $update['email'], $update['first_name'] . ' ' . $update['last_name']);

            return 'updated';
        }

        if (!$this->features->underLimit($context->tenantId, 'max_staff', $this->staff->countActive($context->tenantId))) {
            throw new ImportRowException('Your plan\'s staff limit is reached — upgrade to add more');
        }

        $insert = [
            'uuid' => $this->uuids->generate(),
            'tenant_id' => $context->tenantId,
            'tenant_user_id' => null,
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'],
            'display_name' => $data['display_name'],
            'email' => $data['email'],
            'phone_e164' => $data['phone_e164'],
            'bio' => null,
            'commission_pct' => null,
            'booking_priority' => 0,
            'is_bookable_online' => $data['is_bookable_online'],
            'status' => 'active',
        ];
        $id = $this->staff->insert($insert);
        $this->staff->syncBranches($context->tenantId, $id, $data['branch_ids']);
        $this->staff->syncServices($context->tenantId, $id, $data['service_ids']);
        $this->staff->copyBusinessHours($context->tenantId, $id, $data['branch_ids']);
        $this->rows[$id] = ['id' => $id] + $insert;
        $this->index($id, $data['phone_e164'], $data['email'], $data['first_name'] . ' ' . $data['last_name']);

        return 'created';
    }

    private function index(int $id, mixed $phone, mixed $email, string $name): void
    {
        foreach ([$phone, is_string($email) ? strtolower($email) : null, 'name:' . ImportValues::key($name)] as $key) {
            if (is_string($key) && $key !== '' && $key !== 'name:') {
                $this->byKey[$key] ??= $id;
            }
        }
    }
}
