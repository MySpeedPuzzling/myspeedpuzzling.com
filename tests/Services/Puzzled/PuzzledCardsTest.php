<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Puzzled;

use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetYearRecap;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledCardFacts;
use SpeedPuzzling\Web\Services\Puzzled\EnsureYearRecap;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCards;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardSignature;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\PuzzledCardVariant;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A card's version is everything it draws (a new name = a new URL, never the old bytes under it), its name follows
 * the owner's own privacy, and only a URL this server signed - for exactly that year, variant and language - opens.
 */
final class PuzzledCardsTest extends KernelTestCase
{
    public function testAPrivateOwnersCardCarriesTheCode(): void
    {
        $facts = $this->facts(PlayerFixture::PLAYER_PRIVATE);
        $profile = self::getContainer()->get(GetPlayerProfile::class)->byId(PlayerFixture::PLAYER_PRIVATE);

        self::assertTrue($profile->isPrivateProfile);
        self::assertSame('#' . strtoupper($profile->code), $facts->name);
    }

    public function testTheVersionChangesWithWhatIsDrawn(): void
    {
        $cards = self::getContainer()->get(PuzzledCards::class);
        $facts = $this->facts(PlayerFixture::PLAYER_REGULAR);
        $version = $cards->versionOf($facts, PuzzledCardVariant::Story, 'en');

        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $version);
        self::assertSame($version, $cards->versionOf($facts, PuzzledCardVariant::Story, 'en'));
        self::assertNotSame($version, $cards->versionOf($facts, PuzzledCardVariant::Og, 'en'));
        self::assertNotSame($version, $cards->versionOf($facts, PuzzledCardVariant::Story, 'cs'));

        $renamed = new PuzzledCardFacts($facts->playerId, $facts->year, $facts->tier, 'Another Name', $facts->code, $facts->personality, $facts->solves, $facts->pieces, $facts->seconds, $facts->activeDays, $facts->covers, $facts->colours, $facts->communityPuzzlers, $facts->communitySolves, $facts->communityPieces);
        self::assertNotSame($version, $cards->versionOf($renamed, PuzzledCardVariant::Story, 'en'));

        $morePieces = new PuzzledCardFacts($facts->playerId, $facts->year, $facts->tier, $facts->name, $facts->code, $facts->personality, $facts->solves, $facts->pieces + 1, $facts->seconds, $facts->activeDays, $facts->covers, $facts->colours, $facts->communityPuzzlers, $facts->communitySolves, $facts->communityPieces);
        self::assertNotSame($version, $cards->versionOf($morePieces, PuzzledCardVariant::Story, 'en'));
    }

    public function testTheFormatIsKnownBeforeDrawing(): void
    {
        $facts = $this->facts(PlayerFixture::PLAYER_REGULAR);
        $withPicture = new PuzzledCardFacts($facts->playerId, $facts->year, $facts->tier, $facts->name, $facts->code, $facts->personality, $facts->solves, $facts->pieces, $facts->seconds, $facts->activeDays, ['puzzles/a.jpg', null], $facts->colours, $facts->communityPuzzlers, $facts->communitySolves, $facts->communityPieces);
        $withoutPicture = new PuzzledCardFacts($facts->playerId, $facts->year, $facts->tier, $facts->name, $facts->code, $facts->personality, $facts->solves, $facts->pieces, $facts->seconds, $facts->activeDays, [null], $facts->colours, $facts->communityPuzzlers, $facts->communitySolves, $facts->communityPieces);

        self::assertSame('jpg', PuzzledCards::extensionOf($withPicture, PuzzledCardVariant::Story));
        self::assertSame('png', PuzzledCards::extensionOf($withoutPicture, PuzzledCardVariant::Story));
        self::assertSame('jpg', PuzzledCards::extensionOf($withoutPicture, PuzzledCardVariant::Og));
    }

    public function testOnlyAnUntouchedSignatureOpens(): void
    {
        $signature = new PuzzledCardSignature('a-kernel-secret');
        $token = $signature->token(PlayerFixture::PLAYER_ADMIN, 2026, PuzzledCardVariant::Story, 'en', '0123456789abcdef');

        self::assertMatchesRegularExpression('/^' . PuzzledCardSignature::PATTERN . '$/', $token);
        self::assertSame(
            ['playerId' => PlayerFixture::PLAYER_ADMIN, 'cardVersion' => '0123456789abcdef'],
            $signature->verify($token, 2026, PuzzledCardVariant::Story, 'en'),
        );

        self::assertNull($signature->verify($token, 2027, PuzzledCardVariant::Story, 'en'));
        self::assertNull($signature->verify($token, 2026, PuzzledCardVariant::Og, 'en'));
        self::assertNull($signature->verify($token, 2026, PuzzledCardVariant::Story, 'cs'));
        self::assertNull((new PuzzledCardSignature('another-secret'))->verify($token, 2026, PuzzledCardVariant::Story, 'en'));

        // Another owner or another card version under the same signature
        $otherOwner = str_replace(str_replace('-', '', PlayerFixture::PLAYER_ADMIN), str_replace('-', '', PlayerFixture::PLAYER_REGULAR), $token);
        self::assertNull($signature->verify($otherOwner, 2026, PuzzledCardVariant::Story, 'en'));
        self::assertNull($signature->verify(str_replace('0123456789abcdef', 'fedcba9876543210', $token), 2026, PuzzledCardVariant::Story, 'en'));
        self::assertNull($signature->verify('nonsense', 2026, PuzzledCardVariant::Story, 'en'));
    }

    private function facts(string $playerId): PuzzledCardFacts
    {
        $container = self::getContainer();
        $container->get(EnsureYearRecap::class)->ensure($playerId, 2026);
        $recap = $container->get(GetYearRecap::class)->forOwner($playerId, 2026);
        self::assertNotNull($recap);

        return PuzzledCardFacts::of($recap, $container->get(GetPlayerProfile::class)->byId($playerId));
    }
}
