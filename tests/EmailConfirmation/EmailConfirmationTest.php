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
    public function testTheStep(EmailConfirmationStep $expected, null|string $sent, null|EmailUndeliverable $undeliverable, null|EmailBounceReason $bounce, bool $mustCorrect = false): void
    {
        $of = static fn (bool $due): EmailConfirmation => EmailConfirmation::of(
            'jane@example.com',
            $due,
            $sent === null ? null : TestClock::now()->modify($sent),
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
     * @return iterable<string, array{0: EmailConfirmationStep, 1: null|string, 2: null|EmailUndeliverable, 3: null|EmailBounceReason, 4?: bool}>
     */
    public static function provideSteps(): iterable
    {
        $noSuchAddress = static fn (string $at): EmailUndeliverable => self::undeliverable(EmailSuppressionSource::HardBounce, $at, 'smtp; 550 5.1.1 user unknown');

        yield 'never sent (an account from before)' => [EmailConfirmationStep::AskForCode, null, null, null];
        yield 'on its way' => [EmailConfirmationStep::EnterCode, '-1 minute', null, null];
        yield 'the last hour of the link' => [EmailConfirmationStep::EnterCode, '-23 hours', null, null];
        yield 'too old' => [EmailConfirmationStep::AskForCode, '-25 hours', null, null];
        yield 'a full inbox' => [EmailConfirmationStep::NotAccepted, '-1 minute', null, EmailBounceReason::MailboxFull];
        yield 'not now' => [EmailConfirmationStep::NotAccepted, '-1 minute', null, EmailBounceReason::Temporary];

        yield 'no such address' => [EmailConfirmationStep::WrongAddress, '-10 seconds', $noSuchAddress('-9 seconds'), null, true];
        yield 'no such address, sent before the time was kept' => [EmailConfirmationStep::WrongAddress, null, $noSuchAddress('-9 days'), null, true];
        yield 'tried again, no answer yet' => [EmailConfirmationStep::TryingAgain, '-5 seconds', $noSuchAddress('-9 minutes'), null, true];
        yield 'tried again, silence' => [EmailConfirmationStep::EnterCode, '-2 minutes', $noSuchAddress('-9 minutes'), null];
        yield 'tried again, refused again' => [EmailConfirmationStep::WrongAddress, '-5 seconds', $noSuchAddress('-4 seconds'), null, true];
        yield 'tried again, now a full inbox' => [EmailConfirmationStep::NotAccepted, '-2 minutes', $noSuchAddress('-9 minutes'), EmailBounceReason::MailboxFull];

        yield 'refused for a reason nobody understands' => [EmailConfirmationStep::NotAccepted, '-10 seconds', self::undeliverable(EmailSuppressionSource::HardBounce, '-9 seconds', null), null];
        yield 'they block us' => [EmailConfirmationStep::NotAccepted, '-10 seconds', self::undeliverable(EmailSuppressionSource::HardBounce, '-9 seconds', 'smtp; 550 5.7.1 blocked'), null];
        yield 'a full inbox for weeks' => [EmailConfirmationStep::NotAccepted, '-10 seconds', self::undeliverable(EmailSuppressionSource::MailboxFull, '-9 seconds', null), null];
        yield 'blocked by the team' => [EmailConfirmationStep::NotAccepted, null, self::undeliverable(EmailSuppressionSource::Manual, '-9 days', null), null];
    }

    public function testAnotherEmailIsHeldBackForAMoment(): void
    {
        $sent = static fn (null|string $at): EmailConfirmation => EmailConfirmation::of('jane@example.com', true, $at === null ? null : TestClock::now()->modify($at), null, null, TestClock::now());

        self::assertSame(35, $sent('-10 seconds')->secondsBeforeAnother(TestClock::now()));
        self::assertSame(0, $sent('-10 minutes')->secondsBeforeAnother(TestClock::now()));
        self::assertSame(0, $sent(null)->secondsBeforeAnother(TestClock::now()));
    }

    private static function undeliverable(EmailSuppressionSource $source, string $at, null|string $answer): EmailUndeliverable
    {
        return new EmailUndeliverable('General', $answer, $source, since: new DateTimeImmutable(TestClock::now()->modify($at)->format('Y-m-d H:i:s')));
    }
}
