<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The session keys that say which code /verify is waiting for. Login and
 * sign-up share that one page, so starting either must drop the other's key:
 * a leftover registration id would send a login code down the sign-up path.
 */
final class PendingAuth
{
    public const string LOGIN = 'auth_pending_user_id';
    public const string REGISTRATION = 'auth_pending_registration_id';
    public const string REMEMBER = 'auth_remember';

    /** @param array<mixed> $session */
    public static function beginLogin(array &$session, int $userId, bool $remember): void
    {
        unset($session[self::REGISTRATION]);
        $session[self::LOGIN] = $userId;
        $session[self::REMEMBER] = $remember;
    }

    /** @param array<mixed> $session */
    public static function beginRegistration(array &$session, int $registrationId): void
    {
        unset($session[self::LOGIN], $session[self::REMEMBER]);
        $session[self::REGISTRATION] = $registrationId;
    }
}
