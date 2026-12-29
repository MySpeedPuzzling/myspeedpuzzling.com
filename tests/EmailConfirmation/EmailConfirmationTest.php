<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\EmailConfirmation;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\EmailConfirmation;
use SpeedPuzzling\Web\Results\EmailUndeliverable;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\EmailBounceReason;
use SpeedPuzzling\Web\Value\EmailConfirmationStep;
use SpeedPuzzling\Web\Value\EmailSuppressionSource;

/**
 * How far confirming an address is, and when a new account has to correct it (docs/features/email-confirmation.md)
 */
final class EmailConfirmationTest extends TestCase
{
    #[DataProvider('provideSteps')]
    public function testTheStep(EmailConfirmationStep $expected, null|DateTimeImmutable $sent, null|EmailUndeliverable $undeliverable, null|EmailBounceReason $bounce, bool $mustCorrect = false): void
    {
        $of = static fn (bool $due): EmailConfirmation => EmailConfirmation::of(
            'jane@example.com',
            $due,
            $sent,
            $undeliverable,
            $bounce,
            TestClock::now(),
        );

        self::assertSame($expected, $of(true)->step);
        self::assertSame($mustCorrect, $of(true)->mustCorrectTheAddress());
        self::assertSame($expected, $of(false)->step);
        self::assertFalse($of(false)->mustCorrectTheAddress(), 'Never an account from before the rule');
    }

    /**
     * @return iterable<string, array{0: EmailConfirmationStep, 1: null|DateTimeImmutable, 2: null|EmailUndeliverable, 3: null|EmailBounceReason, 4?: bool}>
     */
    public static function provideSteps(): iterable
    {
        $noSuchAddress = static fn (DateTimeImmutable $at): EmailUndeliverable => self::undeliverable(EmailSuppressionSource::HardBounce, $at, 'smtp; 550 5.1.1 user unknown');

        yield 'never sent (an account from before)' => [EmailConfirmationStep::AskForCode, null, null, null];
        yield 'on its way' => [EmailConfirmationStep::EnterCode, self::at('-1 minute'), null, null];
        yield 'the last hour of the link' => [EmailConfirmationStep::EnterCode, self::at('-23 hours'), null, null];
        yield 'too old' => [EmailConfirmationStep::AskForCode, self::at('-25 hours'), null, null];
        yield 'a full inbox' => [EmailConfirmationStep::NotAccepted, self::at('-1 minute'), null, EmailBounceReason::MailboxFull];
        yield 'not now' => [EmailConfirmationStep::NotAccepted, self::at('-1 minute'), null, EmailBounceReason::Temporary];

        yield 'no such address' => [EmailConfirmationStep::WrongAddress, self::at('-10 seconds'), $noSuchAddress(self::at('-9 seconds')), null, true];
        yield 'no such address, sent before the time was kept' => [EmailConfirmationStep::WrongAddress, null, $noSuchAddress(self::at('-9 days')), null, true];
        yield 'tried again, no answer yet' => [EmailConfirmationStep::TryingAgain, self::at('-5 seconds'), $noSuchAddress(self::at('-9 minutes')), null, true];
        yield 'tried again, silence' => [EmailConfirmationStep::EnterCode, self::at('-2 minutes'), $noSuchAddress(self::at('-9 minutes')), null];
        yield 'tried again, refused again' => [EmailConfirmationStep::WrongAddress, self::at('-5 seconds'), $noSuchAddress(self::at('-4 seconds')), null, true];
        yield 'tried again, now a full inbox' => [EmailConfirmationStep::NotAccepted, self::at('-2 minutes'), $noSuchAddress(self::at('-9 minutes')), EmailBounceReason::MailboxFull];

        yield 'refused for a reason nobody understands' => [EmailConfirmationStep::NotAccepted, self::at('-10 seconds'), self::undeliverable(EmailSuppressionSource::HardBounce, self::at('-9 seconds'), null), null];
        yield 'they block us' => [EmailConfirmationStep::NotAccepted, self::at('-10 seconds'), self::undeliverable(EmailSuppressionSource::HardBounce, self::at('-9 seconds'), 'smtp; 550 5.7.1 blocked'), null];
        yield 'a full inbox for weeks' => [EmailConfirmationStep::NotAccepted, self::at('-10 seconds'), self::undeliverable(EmailSuppressionSource::MailboxFull, self::at('-9 seconds'), null), null];
        yield 'blocked by the team' => [EmailConfirmationStep::NotAccepted, null, self::undeliverable(EmailSuppressionSource::Manual, self::at('-9 days'), null), null];
    }

    public function testAnotherEmailIsHeldBackForAMoment(): void
    {
        $sent = static fn (null|DateTimeImmutable $at): EmailConfirmation => EmailConfirmation::of('jane@example.com', true, $at, null, null, TestClock::now());

        self::assertSame(35, $sent(self::at('-10 seconds'))->secondsBeforeAnother(TestClock::now()));
        self::assertSame(0, $sent(self::at('-10 minutes'))->secondsBeforeAnother(TestClock::now()));
        self::assertSame(0, $sent(null)->secondsBeforeAnother(TestClock::now()));
    }

    private static function undeliverable(EmailSuppressionSource $source, DateTimeImmutable $at, null|string $answer): EmailUndeliverable
    {
        return new EmailUndeliverable('General', $answer, $source, since: new DateTimeImmutable($at->format('Y-m-d H:i:s')));
    }

    private static function at(string $moment): DateTimeImmutable
    {
        return TestClock::now()->modify($moment);
    }
}
