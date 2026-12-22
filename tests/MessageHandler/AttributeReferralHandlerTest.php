<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\Referral;
use SpeedPuzzling\Web\Exceptions\ReferralNotFound;
use SpeedPuzzling\Web\Message\AttributeReferral;
use SpeedPuzzling\Web\Message\ForgetReferral;
use SpeedPuzzling\Web\Message\RememberReferral;
use SpeedPuzzling\Web\Message\SuspendFromReferralProgram;
use SpeedPuzzling\Web\Message\UnsuspendFromReferralProgram;
use SpeedPuzzling\Web\Query\GetPendingReferral;
use SpeedPuzzling\Web\Repository\ReferralRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\AffiliateFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\ReferralSource;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * docs/features/referral-program.md "Remembered on the account": what the account keeps of links and codes, and who
 * gets the referral once the player becomes a member. player1 = PLAYER_REGULAR and player4 = PLAYER_WITH_STRIPE (made
 * active here) are affiliates.
 */
final class AttributeReferralHandlerTest extends KernelTestCase
{
    private const string VISITOR = PlayerFixture::PLAYER_WITH_FAVORITES;

    private MessageBusInterface $messageBus;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->messageBus->dispatch(new UnsuspendFromReferralProgram(PlayerFixture::PLAYER_WITH_STRIPE));
    }

    public function testALinkBecomesAReferral(): void
    {
        $this->link('player1', '-2 days');

        $referral = $this->attribute();
        self::assertNotNull($referral);
        self::assertSame(ReferralSource::Link, $referral->source);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $referral->affiliatePlayer->id->toString());
        self::assertNull($this->remembered(), 'used up');
    }

    public function testTheNewestLinkWinsWhateverOrderTheDevicesBringThem(): void
    {
        $this->link('player4', '-2 days');
        $this->link('player1', '-5 days');
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $this->remembered());

        $this->link('player1', '-1 day');
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $this->remembered());
    }

    public function testATypedCodeBeatsLinks(): void
    {
        $this->link('player4', '-2 days');
        $this->code('player1');
        $this->link('player4', '-1 minute');

        self::assertSame(ReferralSource::Code, $this->attribute()?->source);
    }

    public function testWhatThePlayerRemovedStaysRemovedUntilANewLink(): void
    {
        $this->link('player1', '-2 days');
        $this->messageBus->dispatch(new ForgetReferral(self::VISITOR));
        $this->link('player1', '-2 days');
        $this->messageBus->dispatch(new RememberReferral(self::VISITOR, 'player1', ReferralSource::Link, null));

        self::assertNull($this->remembered());
        self::assertNull($this->attribute());
    }

    public function testACookieWithoutItsTimeOnlyFillsAnEmptyAccount(): void
    {
        $this->messageBus->dispatch(new RememberReferral(self::VISITOR, 'player1', ReferralSource::Link, null));
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $this->remembered());

        $this->messageBus->dispatch(new RememberReferral(self::VISITOR, 'player4', ReferralSource::Link, null));
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $this->remembered());
    }

    public function testALinkIsForgottenAfterThirtyDays(): void
    {
        $this->link('player1', '-31 days');

        self::assertNull($this->attribute());
    }

    public function testNobodyGetsAReferralForAnUnknownSuspendedOrOwnCode(): void
    {
        $this->code('INVALID_CODE_XYZ');
        self::assertNull($this->attribute());

        // Suspended between the click and the purchase
        $this->link('player4', '-2 days');
        $this->messageBus->dispatch(new SuspendFromReferralProgram(PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertNull($this->attribute());

        $this->code('player1', PlayerFixture::PLAYER_REGULAR);
        self::assertNull($this->attribute(PlayerFixture::PLAYER_REGULAR));
    }

    public function testASupporterKeepsTheirAffiliate(): void
    {
        // PLAYER_PRIVATE is PLAYER_REGULAR's supporter (AffiliateFixture)
        $this->code('player4', PlayerFixture::PLAYER_PRIVATE);

        self::assertSame(AffiliateFixture::REFERRAL_ID, $this->attribute(PlayerFixture::PLAYER_PRIVATE)?->id->toString());
    }

    private function link(string $code, string $when): void
    {
        $this->messageBus->dispatch(new RememberReferral(self::VISITOR, $code, ReferralSource::Link, self::at($when)));
    }

    private function code(string $code, string $playerId = self::VISITOR): void
    {
        $this->messageBus->dispatch(new RememberReferral($playerId, $code, ReferralSource::Code, TestClock::now()->modify('-1 hour')));
    }

    private function remembered(): null|string
    {
        return self::getContainer()->get(GetPendingReferral::class)->ofPlayer(self::VISITOR)?->playerId;
    }

    private function attribute(string $playerId = self::VISITOR): null|Referral
    {
        $this->messageBus->dispatch(new AttributeReferral($playerId));

        try {
            return self::getContainer()->get(ReferralRepository::class)->getBySubscriberId($playerId);
        } catch (ReferralNotFound) {
            return null;
        }
    }

    private static function at(string $when): DateTimeImmutable
    {
        return TestClock::now()->modify($when);
    }
}
