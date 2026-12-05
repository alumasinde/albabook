<?php

declare(strict_types=1);

namespace App\Modules\Imports\Importers;

use App\Modules\Appointments\Repositories\AppointmentRepository;
use App\Modules\Appointments\Services\ManualBookingService;
use App\Modules\Appointments\Services\TransitionException;
use App\Modules\Imports\Support\ImportContext;
use App\Modules\Imports\Support\ImportValues;
use App\Modules\Imports\Support\RowResult;
use App\Modules\Services\Repositories\ServiceRepository;
use App\Modules\Staff\Repositories\StaffRepository;
use App\Shared\Time\DateTimeService;
use App\Shared\Validation\PhoneNumber;

/**
 * Future appointments from another booking system. Every row goes through
 * ManualBookingService — the same staff lock, double-booking, resource and
 * customer-matching rules as a booking made on the dashboard — so an import
 * can never create a clash. Customers get no "booking confirmed" message
 * (they already booked); reminders are scheduled as usual.
 *
 * Each row carries an idempotency key built from its content, so uploading
 * the same file twice (or a fixed copy of the skipped rows) never books twice.
 */
final class AppointmentImporter implements RowImporter
{
    /** @var array<string, array{id: int, name: string}> */
    private array $services = [];
    /** @var array<string, int> display name / full name key => staff id */
    private array $staff = [];
    /** @var array<string, array{id: int, timezone: string}> */
    private array $branches = [];
    private ?string $defaultBranch = null;

    public function __construct(
        private readonly ManualBookingService $bookings,
        private readonly AppointmentRepository $appointments,
        private readonly ServiceRepository $serviceRepo,
        private readonly StaffRepository $staffRepo,
        private readonly DateTimeService $dates,
    ) {}

    public function ownsTransaction(): bool
    {
        return true;
    }

    public function permission(): string
    {
        return 'appointments.create';
    }

    public function fields(): array
    {
        return [
            ['key' => 'date', 'label' => 'Date', 'required' => true, 'hint' => '20/12/2026 or 2026-12-20. Only today and later are imported.',
                'aliases' => ['date', 'day', 'appointment date', 'booking date', 'tarehe', 'siku'], 'example' => '20/12/2026'],
            ['key' => 'time', 'label' => 'Start time', 'required' => true, 'hint' => '14:30 or 2:30 PM.',
                'aliases' => ['time', 'start', 'start time', 'from', 'saa', 'muda wa kuanza', 'appointment time'], 'example' => '14:30'],
            ['key' => 'service', 'label' => 'Service', 'required' => true, 'hint' => 'Must match a service name in AlbaBook.',
                'aliases' => ['service', 'services', 'treatment', 'procedure', 'huduma', 'item'], 'example' => 'Box braids'],
            ['key' => 'customer_name', 'label' => 'Customer name', 'required' => true, 'hint' => '',
                'aliases' => ['customer', 'customer name', 'client', 'client name', 'name', 'full name', 'patient', 'mteja', 'jina'], 'example' => 'Grace Wanjiku'],
            ['key' => 'phone', 'label' => 'Customer phone', 'required' => false, 'hint' => 'Phone or email is needed to match the customer.',
                'aliases' => ['phone', 'phone no', 'phone number', 'mobile', 'customer phone', 'client phone', 'tel', 'contact', 'simu'], 'example' => '0712 345 678'],
            ['key' => 'email', 'label' => 'Customer email', 'required' => false, 'hint' => '',
                'aliases' => ['email', 'e mail', 'customer email', 'client email', 'barua pepe'], 'example' => 'grace@example.com'],
            ['key' => 'staff', 'label' => 'Staff', 'required' => false, 'hint' => 'Empty: the first free staff member who offers the service.',
                'aliases' => ['staff', 'staff name', 'stylist', 'therapist', 'doctor', 'with', 'provider', 'employee', 'mfanyakazi'], 'example' => 'Amina O.'],
            ['key' => 'branch', 'label' => 'Branch', 'required' => false, 'hint' => 'Empty: your main branch.',
                'aliases' => ['branch', 'location', 'outlet', 'tawi'], 'example' => ''],
            ['key' => 'notes', 'label' => 'Notes', 'required' => false, 'hint' => '',
                'aliases' => ['notes', 'note', 'comments', 'remarks', 'maelezo'], 'example' => 'Bring own extensions'],
        ];
    }

    public function begin(ImportContext $context): void
    {
        $this->services = [];
        foreach ($this->serviceRepo->importIndex($context->tenantId) as $service) {
            if ((int) $service['is_active'] === 1) {
                $this->services[ImportValues::key((string) $service['name'])] ??= ['id' => (int) $service['id'], 'name' => (string) $service['name']];
            }
        }
        $this->staff = [];
        foreach ($this->staffRepo->importIndex($context->tenantId) as $member) {
            if ((string) $member['status'] !== 'active') {
                continue;
            }
            foreach ([(string) $member['display_name'], $member['first_name'] . ' ' . $member['last_name'], (string) $member['first_name']] as $name) {
                $this->staff[ImportValues::key($name)] ??= (int) $member['id'];
            }
        }
        $this->branches = [];
        $this->defaultBranch = null;
        foreach ($this->serviceRepo->branches($context->tenantId) as $branch) {
            if ($context->branchIds !== null && !in_array((int) $branch['id'], $context->branchIds, true)) {
                continue;
            }
            $key = ImportValues::key((string) $branch['name']);
            $this->branches[$key] = ['id' => (int) $branch['id'], 'timezone' => (string) ($branch['timezone'] ?: $context->timezone)];
            $this->defaultBranch ??= $key;
        }
    }

    public function check(array $values, ImportContext $context): RowResult
    {
        $dateText = trim($values['date'] ?? '');
        $date = ImportValues::calendarDate($dateText);
        if ($date === null) {
            return RowResult::invalid($dateText === '' ? 'No date' : "Date \"{$dateText}\" is not understood");
        }
        $timeText = trim($values['time'] ?? '');
        $time = ImportValues::time($timeText);
        if ($time === null) {
            return RowResult::invalid($timeText === '' ? 'No start time' : "Time \"{$timeText}\" is not understood");
        }

        $branchText = trim($values['branch'] ?? '');
        $branchKey = $branchText === '' ? $this->defaultBranch : ImportValues::key($branchText);
        $branch = $branchKey !== null ? ($this->branches[$branchKey] ?? null) : null;
        if ($branch === null) {
            return RowResult::invalid($branchText === '' ? 'No branch you manage' : "Unknown branch \"{$branchText}\"");
        }

        $start = $this->dates->localToUtc($date, $time, $branch['timezone']);
        if ($start === null) {
            return RowResult::invalid("{$date} {$time} does not exist in your time zone");
        }
        if ($start <= $this->dates->now()) {
            return RowResult::invalid("{$date} {$time} has already passed — only future appointments are imported");
        }

        $serviceText = trim($values['service'] ?? '');
        $service = $this->services[ImportValues::key($serviceText)] ?? null;
        if ($service === null) {
            return RowResult::invalid($serviceText === '' ? 'No service' : "Unknown service \"{$serviceText}\" — import or add it first");
        }

        $staffText = trim($values['staff'] ?? '');
        $staffId = null;
        if ($staffText !== '') {
            $staffId = $this->staff[ImportValues::key($staffText)] ?? null;
            if ($staffId === null) {
                return RowResult::invalid("Unknown staff member \"{$staffText}\"");
            }
        }

        $name = trim((string) preg_replace('/\s+/u', ' ', $values['customer_name'] ?? ''));
        if ($name === '') {
            return RowResult::invalid('No customer name');
        }
        if (mb_strlen($name) > 150) {
            return RowResult::invalid('Customer name is longer than 150 characters');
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
        if ($phone === null && $email === null) {
            return RowResult::invalid('No phone or email for the customer');
        }
        $notes = trim($values['notes'] ?? '') ?: null;
        if ($notes !== null && mb_strlen($notes) > 1000) {
            return RowResult::invalid('Notes are longer than 1,000 characters');
        }

        // Same row content => same key, so re-uploads replay instead of rebooking.
        $key = 'imp-' . sha1(implode('|', [$branch['id'], $date, $time, $service['id'], (string) $staffId, (string) ($phone ?? $email)]));
        $existing = $this->appointments->findByIdempotencyKey($context->tenantId, $key);

        return new RowResult(
            data: [
                'branch_id' => $branch['id'], 'timezone' => $branch['timezone'],
                'date' => $date, 'time' => $time, 'service_id' => $service['id'], 'staff_id' => $staffId,
                'customer' => ['name' => $name, 'phone' => $phone, 'email' => $email, 'notes' => $notes],
                'idempotency_key' => $key,
            ],
            existingId: $existing !== null ? (int) $existing['id'] : null,
            duplicateOf: $key,
        );
    }

    public function commit(RowResult $row, ImportContext $context): string
    {
        if ($row->existingId !== null) {
            // A booked appointment is never overwritten by a spreadsheet.
            return 'skipped';
        }
        $data = $row->data;
        $candidates = $data['staff_id'] !== null
            ? [(int) $data['staff_id']]
            : $this->staffRepo->performers($context->tenantId, (int) $data['service_id'], (int) $data['branch_id']);
        if ($candidates === []) {
            throw new ImportRowException('Nobody at this branch offers that service');
        }
        $override = $context->allowOutsideHours && $context->can('appointments.override_policy');

        $lastError = 'That time is not available';
        foreach ($candidates as $staffId) {
            try {
                $result = $this->bookings->create(
                    $context->tenantId,
                    (int) $data['branch_id'],
                    (string) $data['timezone'],
                    $staffId,
                    (int) $data['service_id'],
                    (string) $data['date'],
                    (string) $data['time'],
                    $data['customer'],
                    'import',
                    'en',
                    $context->currency,
                    $context->userId,
                    'tenant_user',
                    $override,
                    null,
                    (string) $data['idempotency_key'],
                );

                return $result['existing'] ? 'skipped' : 'created';
            } catch (TransitionException $e) {
                $lastError = self::reason($e);
                // With a named staff member there is nobody else to try.
                if ($data['staff_id'] !== null || !in_array($e->apiCode, ['SLOT_UNAVAILABLE', 'STAFF_UNAVAILABLE', 'OUTSIDE_HOURS', 'RESOURCE_UNAVAILABLE'], true)) {
                    break;
                }
            }
        }

        throw new ImportRowException($lastError);
    }

    private static function reason(TransitionException $e): string
    {
        return match ($e->apiCode) {
            'SLOT_UNAVAILABLE' => 'Clashes with another booking for that staff member',
            'OUTSIDE_HOURS' => 'Outside working hours (tick "allow outside working hours" to import it anyway)',
            'RESOURCE_UNAVAILABLE' => 'No room or equipment free at that time',
            'BOOKING_LIMIT' => 'Your plan\'s monthly booking limit is reached',
            default => rtrim($e->getMessage(), '.'),
        };
    }
}
