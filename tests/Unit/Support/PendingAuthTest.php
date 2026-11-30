<?php

declare(strict_types=1);

namespace App\Tests\Unit\Support;

use App\Support\PendingAuth;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PendingAuth::class)]
final class PendingAuthTest extends TestCase
{
    /**
     * /verify runs the registration path whenever a registration id is in the
     * session. One left over from an earlier visit to the sign-up form turned
     * every later login code into "Invalid code or expired" for that browser.
     */
    public function testALoginDropsAnEarlierRegistration(): void
    {
        $session = [PendingAuth::REGISTRATION => -1];

        PendingAuth::beginLogin($session, 42, true);

        $this->assertSame([PendingAuth::LOGIN => 42, PendingAuth::REMEMBER => true], $session);
    }

    public function testARegistrationDropsAnEarlierLogin(): void
    {
        $session = [PendingAuth::LOGIN => 42, PendingAuth::REMEMBER => true, 'csrf_token' => 't'];

        PendingAuth::beginRegistration($session, 7);

        $this->assertSame(['csrf_token' => 't', PendingAuth::REGISTRATION => 7], $session);
    }
}
