<?php

declare(strict_types=1);

namespace App\Modules\Auth\Repositories;

use App\Core\Database\Database;

/**
 * Login telemetry used for the soft per-account delay and the hard per-IP cap
 * (auth.md §8b). Nothing here locks an account out permanently.
 */
final class LoginAttemptRepository
{
    public function __construct(private readonly Database $db) {}

    public function record(?string $email, string $ipAddress, bool $successful, string $userAgent): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO login_attempts (email, ip_address, successful, user_agent)
             VALUES (:email, :ip, :successful, :ua)',
        )->execute([
            'email' => $email === null || $email === '' ? null : mb_substr($email, 0, 254),
            'ip' => $ipAddress === '' ? null : $ipAddress,
            'successful' => $successful ? 1 : 0,
            'ua' => mb_substr($userAgent, 0, 255),
        ]);
    }
}
