<?php

declare(strict_types=1);

namespace App\Modules\Imports\Importers;

use App\Modules\Customers\Repositories\CustomerRepository;
use App\Modules\Imports\Support\ImportContext;
use App\Modules\Imports\Support\ImportValues;
use App\Modules\Imports\Support\RowResult;
use App\Shared\Support\UuidFactory;
use App\Shared\Validation\PhoneNumber;

/**
 * Customers: matched to existing records by phone first, then e-mail — the
 * same keys the booking flow uses — so an imported customer who later books
 * online is recognised instead of duplicated.
 */
final class CustomerImporter implements RowImporter
{
    /** @var array<string, int> phone_e164 / lowercased email => customer id */
    private array $byKey = [];

    public function __construct(
        private readonly CustomerRepository $customers,
        private readonly UuidFactory $uuids,
    ) {}

    public function ownsTransaction(): bool
    {
        return false;
    }

    public function permission(): string
    {
        return 'customers.create';
    }

    public function fields(): array
    {
        return [
            ['key' => 'full_name', 'label' => 'Full name', 'required' => false, 'hint' => 'Or map first and last name separately.',
                'aliases' => ['name', 'full name', 'customer', 'customer name', 'client', 'client name', 'jina', 'jina kamili', 'mteja', 'majina', 'patient', 'patient name'],
                'example' => 'Grace Wanjiku'],
            ['key' => 'first_name', 'label' => 'First name', 'required' => false, 'hint' => '',
                'aliases' => ['first name', 'firstname', 'given name', 'jina la kwanza', 'fname'], 'example' => 'Grace'],
            ['key' => 'last_name', 'label' => 'Last name', 'required' => false, 'hint' => '',
                'aliases' => ['last name', 'lastname', 'surname', 'family name', 'other names', 'jina la mwisho', 'lname'], 'example' => 'Wanjiku'],
            ['key' => 'phone', 'label' => 'Phone', 'required' => false, 'hint' => '0712 345 678, 254712345678 and +254712345678 all work.',
                'aliases' => ['phone', 'phone no', 'phone number', 'mobile', 'mobile no', 'mobile number', 'cell', 'cellphone', 'tel', 'telephone', 'contact', 'contacts', 'simu', 'namba ya simu', 'nambari ya simu', 'whatsapp', 'msisdn'],
                'example' => '0712 345 678'],
            ['key' => 'email', 'label' => 'Email', 'required' => false, 'hint' => '',
                'aliases' => ['email', 'e mail', 'email address', 'mail', 'barua pepe'], 'example' => 'grace@example.com'],
            ['key' => 'notes', 'label' => 'Notes', 'required' => false, 'hint' => 'Allergies, preferences…',
                'aliases' => ['notes', 'note', 'comments', 'comment', 'remarks', 'maelezo', 'details'], 'example' => 'Prefers morning visits'],
        ];
    }

    public function begin(ImportContext $context): void
    {
        $this->byKey = $this->customers->matchIndex($context->tenantId);
    }

    public function check(array $values, ImportContext $context): RowResult
    {
        $full = trim($values['full_name'] ?? '');
        $first = trim($values['first_name'] ?? '');
        $last = trim($values['last_name'] ?? '');
        if ($first === '' && $last === '' && $full !== '') {
            [$first, $last] = ImportValues::splitName($full);
        } elseif ($first === '' && $last !== '') {
            [$first, $last] = [$last, ''];
        }
        if ($first === '') {
            return RowResult::invalid('No name');
        }
        if (mb_strlen($first) > 100 || mb_strlen($last) > 100) {
            return RowResult::invalid('Name is longer than 100 characters');
        }

        $rawPhone = trim($values['phone'] ?? '');
        $phone = null;
        if ($rawPhone !== '') {
            $phone = PhoneNumber::normalise($rawPhone);
            if ($phone === null) {
                return RowResult::invalid("Phone \"{$rawPhone}\" is not a valid number");
            }
        }
        $rawEmail = trim($values['email'] ?? '');
        $email = null;
        if ($rawEmail !== '') {
            $email = strtolower($rawEmail);
            if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return RowResult::invalid("Email \"{$rawEmail}\" is not valid");
            }
        }
        if ($phone === null && $email === null) {
            return RowResult::invalid('No phone or email');
        }

        // Notes are private: only members allowed to read them may write them.
        $notes = $context->can('customers.view_notes') ? (trim($values['notes'] ?? '') ?: null) : null;
        if ($notes !== null && mb_strlen($notes) > 5000) {
            return RowResult::invalid('Notes are longer than 5,000 characters');
        }

        $existing = ($phone !== null ? ($this->byKey[$phone] ?? null) : null)
            ?? ($email !== null ? ($this->byKey[$email] ?? null) : null);

        return new RowResult(
            data: ['first_name' => $first, 'last_name' => $last, 'phone_e164' => $phone, 'email' => $email, 'notes' => $notes],
            existingId: $existing,
            duplicateOf: $phone ?? $email,
        );
    }

    public function commit(RowResult $row, ImportContext $context): string
    {
        $data = $row->data;
        $phone = $data['phone_e164'];
        $email = $data['email'];

        if ($row->existingId !== null) {
            if (!$context->can('customers.update')) {
                throw new ImportRowException('Already in AlbaBook, and you cannot edit customers');
            }
            $customerId = $row->existingId;
            // Fill in, never blank out: empty cells keep what is stored, and a
            // contact detail that belongs to another customer is left alone.
            $changes = ['first_name' => $data['first_name']];
            if ($data['last_name'] !== '') {
                $changes['last_name'] = $data['last_name'];
            }
            foreach (['phone_e164' => $phone, 'email' => $email] as $column => $value) {
                if ($value !== null && (($this->byKey[$value] ?? $customerId) === $customerId)) {
                    $changes[$column] = $value;
                }
            }
            if ($data['notes'] !== null) {
                $changes['notes'] = $data['notes'];
            }
            $this->customers->update($context->tenantId, $customerId, $changes);
            $current = $this->customers->contactKeys($context->tenantId, $customerId);
            $this->customers->syncMatchKeys($context->tenantId, $customerId, $current['phone'], $current['email']);
            $this->remember($customerId, $current['phone'], $current['email']);

            return 'updated';
        }

        $customerId = $this->customers->insert($data + [
            'uuid' => $this->uuids->generate(),
            'tenant_id' => $context->tenantId,
        ]);
        $this->customers->syncMatchKeys($context->tenantId, $customerId, $phone, $email);
        $this->remember($customerId, $phone, $email);

        return 'created';
    }

    private function remember(int $customerId, ?string $phone, ?string $email): void
    {
        foreach ([$phone, $email] as $key) {
            if ($key !== null && $key !== '') {
                $this->byKey[$key] ??= $customerId;
            }
        }
    }
}
