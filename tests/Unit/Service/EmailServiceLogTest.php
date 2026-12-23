<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\EmailService;
use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The production send path writes to the PHP error log. A login code there is
 * a working credential, and an address there outlives the account's erasure.
 */
#[CoversClass(EmailService::class)]
final class EmailServiceLogTest extends TestCase
{
    private const string RECIPIENT = 'driver@example.invalid';
    private const string CODE = '482913';

    private string $logFile;

    protected function setUp(): void
    {
        $this->logFile = sys_get_temp_dir() . '/gpro-mail-log-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        @unlink($this->logFile);
    }

    public function testASentCodeLogsTheOutcomeWithoutTheCodeOrTheAddress(): void
    {
        $log = $this->logOf(null, static fn (EmailService $mail): bool
            => $mail->sendVerificationCode(self::RECIPIENT, self::CODE), true);

        $this->assertStringContainsString('[EmailService] handed off', $log);
        $this->assertStringNotContainsString(self::CODE, $log);
        $this->assertStringNotContainsString(self::RECIPIENT, $log);
    }

    public function testAFailedSendLogsTheReasonWithoutAnyAddress(): void
    {
        $reason = 'SMTP Error: The following recipients failed: ' . self::RECIPIENT . ': mailbox full';
        $log = $this->logOf($reason, static fn (EmailService $mail): bool
            => $mail->sendVerificationCode(self::RECIPIENT, self::CODE), false);

        $this->assertStringContainsString('[EmailService] send failed', $log);
        $this->assertStringContainsString('mailbox full', $log);
        $this->assertStringNotContainsString(self::CODE, $log);
        $this->assertStringNotContainsString(self::RECIPIENT, $log);
    }

    public function testAFailedContactMessageDoesNotLogTheReplyToAddress(): void
    {
        $sender = 'manager@example.invalid';
        $log = $this->logOf('Invalid address: (Reply-To): ' . $sender, static fn (EmailService $mail): bool
            => $mail->sendContactMessage($sender, 'manager', 'Other', 'Hello'), false);

        $this->assertStringContainsString('[EmailService] send failed', $log);
        $this->assertStringNotContainsString($sender, $log);
    }

    /**
     * Runs $send against a transport that succeeds, or fails with $failure, and
     * returns what reached the error log.
     *
     * @param \Closure(EmailService): bool $send
     */
    private function logOf(?string $failure, \Closure $send, bool $expected): string
    {
        $transport = new class ($failure) extends PHPMailer {
            public function __construct(private readonly ?string $failure)
            {
                parent::__construct(true);
            }

            public function send(): bool
            {
                if ($this->failure !== null) {
                    $this->ErrorInfo = $this->failure;
                    throw new Exception($this->failure);
                }

                return true;
            }
        };
        $service = new EmailService([
            'host' => 'localhost', 'port' => 25,
            'from' => 'admin@example.invalid', 'from_name' => 'GPRO Test',
            'is_dev' => false,
        ], static fn (): PHPMailer => $transport);

        // PHPUnit swaps error_log per test, so the capture lives inside the call.
        $previous = ini_set('error_log', $this->logFile);
        try {
            $this->assertSame($expected, $send($service));
        } finally {
            ini_set('error_log', (string) $previous);
        }

        return (string) @file_get_contents($this->logFile);
    }
}
