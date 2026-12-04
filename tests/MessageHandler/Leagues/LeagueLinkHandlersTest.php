<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\Leagues;

use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Message\LinkLeagueParticipant;
use SpeedPuzzling\Web\Message\UnlinkLeagueParticipant;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;

/**
 * LinkLeagueParticipant / UnlinkLeagueParticipant (docs/features/leagues/README.md "Who is which team").
 */
final class LeagueLinkHandlersTest extends LeagueHandlerTestCase
{
    public function testALinkIsWrittenOncePerParticipantPerDivisionAndReplacesALinkToAnotherTeamOfTheDivision(): void
    {
        $walkIn = LeagueFixture::PARTICIPANT_A_WALK_IN_1;
        $this->messageBus->dispatch(new LinkLeagueParticipant(LeagueFixture::LEAGUE_PAIRS, $walkIn, LeagueFixture::ENTRANT_TEA_AND_TILES, actingPlayerId: PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertSame([['entrant_id' => LeagueFixture::ENTRANT_TEA_AND_TILES, 'kind' => 'linked', 'substitute' => false, 'via' => 'organiser', 'created_by_player_id' => PlayerFixture::PLAYER_WITH_STRIPE]], $this->links($walkIn));

        $this->clear();
        $this->messageBus->dispatch(new LinkLeagueParticipant(LeagueFixture::LEAGUE_PAIRS, $walkIn, LeagueFixture::ENTRANT_LAZY_EDGES, substitute: true));
        self::assertSame([['entrant_id' => LeagueFixture::ENTRANT_LAZY_EDGES, 'kind' => 'linked', 'substitute' => true, 'via' => 'organiser', 'created_by_player_id' => null]], $this->links($walkIn));

        // The same pair again only changes the mark
        $this->clear();
        $this->messageBus->dispatch(new LinkLeagueParticipant(LeagueFixture::LEAGUE_PAIRS, $walkIn, LeagueFixture::ENTRANT_LAZY_EDGES));
        self::assertFalse($this->links($walkIn)[0]['substitute']);
        self::assertCount(1, $this->links($walkIn));

        // A team of the other division is linked next to it - a person plays for a team in each division
        $this->clear();
        $this->messageBus->dispatch(new LinkLeagueParticipant(LeagueFixture::LEAGUE_PAIRS, $walkIn, LeagueFixture::ENTRANT_CORNER_CREW));
        self::assertEquals([LeagueFixture::ENTRANT_CORNER_CREW, LeagueFixture::ENTRANT_LAZY_EDGES], array_column($this->links($walkIn), 'entrant_id'));
    }

    public function testARemovedTeamTakesNoLink(): void
    {
        try {
            $this->messageBus->dispatch(new LinkLeagueParticipant(LeagueFixture::LEAGUE_PAIRS, LeagueFixture::PARTICIPANT_A_WALK_IN_1, LeagueFixture::ENTRANT_PAPER_MOONS));
            self::fail('LeagueLinkRefused expected');
        } catch (LeagueLinkRefused $exception) {
            self::assertSame(LeagueLinkRefused::TEAM_REMOVED, $exception->reason);
            self::assertSame(422, $exception->getStatusCode());
        }
    }

    public function testAParticipantOfAnEventOutsideTheLeagueIsRefused(): void
    {
        try {
            $this->messageBus->dispatch(new LinkLeagueParticipant(LeagueFixture::LEAGUE_PAIRS, OfficialResultsFixture::PARTICIPANT_ANNA, LeagueFixture::ENTRANT_CORNER_CREW));
            self::fail('LeagueLinkRefused expected');
        } catch (LeagueLinkRefused $exception) {
            self::assertSame(LeagueLinkRefused::NOT_IN_LEAGUE, $exception->reason);
        }

        $this->expectException(CompetitionParticipantNotFound::class);
        $this->messageBus->dispatch(new LinkLeagueParticipant(LeagueFixture::LEAGUE_PAIRS, 'not-a-uuid', LeagueFixture::ENTRANT_CORNER_CREW));
    }

    public function testUnlinkAlwaysEndsInARefusalSoNothingDerivesThePairAgain(): void
    {
        // Explicit: Sam's substitute link turns into a refusal, his link to Tea & Tiles (Relaxed) stays
        $this->messageBus->dispatch(new UnlinkLeagueParticipant(LeagueFixture::LEAGUE_PAIRS, LeagueFixture::PARTICIPANT_A_SUB_SAM, LeagueFixture::ENTRANT_SKY_PIECES, actingPlayerId: PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertSame(
            [LeagueFixture::ENTRANT_TEA_AND_TILES => 'linked', LeagueFixture::ENTRANT_SKY_PIECES => 'refused'],
            array_column($this->links(LeagueFixture::PARTICIPANT_A_SUB_SAM), 'kind', 'entrant_id'),
        );
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM league_entrant_link WHERE participant_id = :id AND entrant_id = :team AND NOT substitute AND created_by_player_id = :by", ['id' => LeagueFixture::PARTICIPANT_A_SUB_SAM, 'team' => LeagueFixture::ENTRANT_SKY_PIECES, 'by' => PlayerFixture::PLAYER_WITH_STRIPE]));

        // Derived (the ticket on the first member): a refused link
        $this->clear();
        $this->messageBus->dispatch(new UnlinkLeagueParticipant(LeagueFixture::LEAGUE_PAIRS, LeagueFixture::PARTICIPANT_A_CORNER_1, LeagueFixture::ENTRANT_CORNER_CREW, actingPlayerId: PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertSame([['entrant_id' => LeagueFixture::ENTRANT_CORNER_CREW, 'kind' => 'refused', 'substitute' => false, 'via' => 'organiser', 'created_by_player_id' => PlayerFixture::PLAYER_WITH_STRIPE]], $this->links(LeagueFixture::PARTICIPANT_A_CORNER_1));

        // Again: nothing more
        $this->clear();
        $this->messageBus->dispatch(new UnlinkLeagueParticipant(LeagueFixture::LEAGUE_PAIRS, LeagueFixture::PARTICIPANT_A_CORNER_1, LeagueFixture::ENTRANT_CORNER_CREW));
        self::assertCount(1, $this->links(LeagueFixture::PARTICIPANT_A_CORNER_1));

        // Linking the pair again lifts the veto
        $this->clear();
        $this->messageBus->dispatch(new LinkLeagueParticipant(LeagueFixture::LEAGUE_PAIRS, LeagueFixture::PARTICIPANT_A_CORNER_1, LeagueFixture::ENTRANT_CORNER_CREW));
        self::assertSame('linked', $this->links(LeagueFixture::PARTICIPANT_A_CORNER_1)[0]['kind']);
    }

    public function testARefusalOfAnotherTeamStaysWhenLinking(): void
    {
        $this->messageBus->dispatch(new UnlinkLeagueParticipant(LeagueFixture::LEAGUE_PAIRS, LeagueFixture::PARTICIPANT_A_WALK_IN_1, LeagueFixture::ENTRANT_SKY_PIECES));
        $this->clear();
        $this->messageBus->dispatch(new LinkLeagueParticipant(LeagueFixture::LEAGUE_PAIRS, LeagueFixture::PARTICIPANT_A_WALK_IN_1, LeagueFixture::ENTRANT_TEA_AND_TILES));

        self::assertEquals(
            [LeagueFixture::ENTRANT_SKY_PIECES => 'refused', LeagueFixture::ENTRANT_TEA_AND_TILES => 'linked'],
            array_column($this->links(LeagueFixture::PARTICIPANT_A_WALK_IN_1), 'kind', 'entrant_id'),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function links(string $participantId): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT entrant_id, kind, substitute, via, created_by_player_id FROM league_entrant_link WHERE participant_id = :id ORDER BY kind, entrant_id',
            ['id' => $participantId],
        );

        return $rows;
    }
}
