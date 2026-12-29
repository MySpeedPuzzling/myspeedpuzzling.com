<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\EmailConfirmation;

use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Services\EmailConfirmationCode;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Component\Clock\MockClock;

final class EmailConfirmationCodeTest extends TestCase
{
    public function testItLivesAtLeastADayAndAtMostTwo(): void
    {
        $clock = new MockClock(TestClock::now());
        $codes = new EmailConfirmationCode('a-secret', $clock);
        $account = $this->account('msp|one', 'one@example.com');
        $code = $codes->current($account);

        self::assertMatchesRegularExpression('/^\d{6}$/', $code);
        self::assertTrue($codes->matches($account, $code));
        $clock->sleep(24 * 3600);
        self::assertTrue($codes->matches($account, $code), 'As long as the link');
        self::assertNotSame($code, $codes->current($account));
        $clock->sleep(24 * 3600);
        self::assertFalse($codes->matches($account, $code));
    }

    public function testItBelongsToOneAccountOneAddressAndOneSite(): void
    {
        $clock = new MockClock(TestClock::now());
        $codes = new EmailConfirmationCode('a-secret', $clock);
        $account = $this->account('msp|one', 'one@example.com');
        $code = $codes->current($account);

        self::assertFalse($codes->matches($this->account('msp|two', 'one@example.com'), $code));
        self::assertFalse($codes->matches($this->account('msp|one', 'two@example.com'), $code));
        self::assertFalse(new EmailConfirmationCode('another-secret', $clock)->matches($account, $code));
    }

    private function account(string $userId, string $email): UserAccount
    {
        return new UserAccount(Uuid::uuid7(), $userId, $email, TestClock::now());
    }
}
