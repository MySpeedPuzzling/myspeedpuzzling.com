<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Security;

use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingViewer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * LEAGUE_EDIT = edit rights on the league's home (docs/features/leagues/README.md "Permissions"): PLAYER_WITH_STRIPE
 * owns the Brookfield series and created Riverbend; PLAYER_WITH_FAVORITES maintains Riverbend only. LEAGUE_DELETE = the
 * home's owner and admins (as deleting the home itself).
 */
final class LeagueEditVoterTest extends KernelTestCase
{
    public function testTheHomesTeamAndAdminsEditTheLeague(): void
    {
        self::assertTrue($this->isGranted(PlayerFixture::PLAYER_WITH_STRIPE, LeagueFixture::LEAGUE_PAIRS));
        self::assertTrue($this->isGranted(PlayerFixture::PLAYER_WITH_STRIPE, LeagueFixture::LEAGUE_RIVERBEND));
        self::assertTrue($this->isGranted(PlayerFixture::PLAYER_WITH_FAVORITES, LeagueFixture::LEAGUE_RIVERBEND));
        self::assertTrue($this->isGranted(PlayerFixture::PLAYER_ADMIN, LeagueFixture::LEAGUE_PAIRS));
        self::assertTrue($this->isGranted(PlayerFixture::PLAYER_ADMIN, LeagueFixture::LEAGUE_QUIET_PINES));
    }

    public function testNobodyElse(): void
    {
        self::assertFalse($this->isGranted(PlayerFixture::PLAYER_WITH_FAVORITES, LeagueFixture::LEAGUE_PAIRS));
        self::assertFalse($this->isGranted(PlayerFixture::PLAYER_REGULAR, LeagueFixture::LEAGUE_PAIRS));
        self::assertFalse($this->isGranted(PlayerFixture::PLAYER_REGULAR, LeagueFixture::LEAGUE_RIVERBEND));
        self::assertFalse($this->isGranted(PlayerFixture::PLAYER_ADMIN, '018d0060-0000-0000-0000-00000000ffff'), 'no such league');
        self::assertFalse($this->isGranted(PlayerFixture::PLAYER_ADMIN, 'not-a-uuid'));
    }

    public function testOnlyTheHomesOwnerAndAdminsDeleteTheLeague(): void
    {
        self::assertTrue($this->isGranted(PlayerFixture::PLAYER_WITH_STRIPE, LeagueFixture::LEAGUE_PAIRS, LeagueEditVoter::LEAGUE_DELETE), 'owns the series');
        self::assertTrue($this->isGranted(PlayerFixture::PLAYER_WITH_STRIPE, LeagueFixture::LEAGUE_RIVERBEND, LeagueEditVoter::LEAGUE_DELETE), 'created the organization');
        self::assertTrue($this->isGranted(PlayerFixture::PLAYER_ADMIN, LeagueFixture::LEAGUE_RIVERBEND, LeagueEditVoter::LEAGUE_DELETE));
        self::assertTrue($this->isGranted(PlayerFixture::PLAYER_ADMIN, LeagueFixture::LEAGUE_QUIET_PINES, LeagueEditVoter::LEAGUE_DELETE));

        self::assertFalse($this->isGranted(PlayerFixture::PLAYER_WITH_FAVORITES, LeagueFixture::LEAGUE_RIVERBEND, LeagueEditVoter::LEAGUE_DELETE), 'a maintainer edits but does not delete');
        self::assertFalse($this->isGranted(PlayerFixture::PLAYER_WITH_FAVORITES, LeagueFixture::LEAGUE_PAIRS, LeagueEditVoter::LEAGUE_DELETE));
        self::assertFalse($this->isGranted(PlayerFixture::PLAYER_REGULAR, LeagueFixture::LEAGUE_RIVERBEND, LeagueEditVoter::LEAGUE_DELETE));
        self::assertFalse($this->isGranted(PlayerFixture::PLAYER_ADMIN, '018d0060-0000-0000-0000-00000000ffff', LeagueEditVoter::LEAGUE_DELETE), 'no such league');
    }

    public function testNobodySignedInEditsNothing(): void
    {
        self::bootKernel();

        self::assertFalse(self::getContainer()->get(AuthorizationCheckerInterface::class)->isGranted(LeagueEditVoter::LEAGUE_EDIT, LeagueFixture::LEAGUE_PAIRS));
    }

    private function isGranted(string $playerId, string $leagueId, string $attribute = LeagueEditVoter::LEAGUE_EDIT): bool
    {
        if (self::$booted === false) {
            self::bootKernel();
        }

        TestingViewer::signIn(self::getContainer(), $playerId);

        return self::getContainer()->get(AuthorizationCheckerInterface::class)->isGranted($attribute, $leagueId);
    }
}
