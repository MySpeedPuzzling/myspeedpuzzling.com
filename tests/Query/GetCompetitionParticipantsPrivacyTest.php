<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use SpeedPuzzling\Web\Query\GetCompetitionParticipants;
use SpeedPuzzling\Web\Results\ConnectedCompetitionParticipant;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionParticipantFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class GetCompetitionParticipantsPrivacyTest extends KernelTestCase
{
    private GetCompetitionParticipants $getCompetitionParticipants;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->getCompetitionParticipants = self::getContainer()->get(GetCompetitionParticipants::class);
    }

    public function testPrivatePlayerHasIsPrivateFlag(): void
    {
        $participants = $this->getCompetitionParticipants->getConnectedParticipants(
            CompetitionFixture::COMPETITION_WJPC_2024,
        );

        $privateParticipant = null;
        $regularParticipant = null;

        foreach ($participants as $participant) {
            if ($participant->participantId === CompetitionParticipantFixture::PARTICIPANT_PRIVATE) {
                $privateParticipant = $participant;
            }
            if ($participant->participantId === CompetitionParticipantFixture::PARTICIPANT_CONNECTED) {
                $regularParticipant = $participant;
            }
        }

        self::assertNotNull($privateParticipant, 'Private participant should be in results');
        self::assertTrue($privateParticipant->isPrivate, 'Private player should have isPrivate=true');

        self::assertNotNull($regularParticipant, 'Regular participant should be in results');
        self::assertFalse($regularParticipant->isPrivate, 'Regular player should have isPrivate=false');
    }

    public function testAPrivatePlayerKeepsTheEventsNameOnlyExceptForHerself(): void
    {
        $privateRow = function (null|string $viewerPlayerId): ConnectedCompetitionParticipant {
            foreach ($this->getCompetitionParticipants->getConnectedParticipants(CompetitionFixture::COMPETITION_WJPC_2024, viewerPlayerId: $viewerPlayerId) as $participant) {
                if ($participant->participantId === CompetitionParticipantFixture::PARTICIPANT_PRIVATE) {
                    return $participant;
                }
            }

            self::fail('The private participant is not listed.');
        };

        // Anybody but her (no viewer here = nobody on her allow list): the event's name, no profile, the event's country
        $masked = $privateRow(null);
        self::assertSame('Secret Player', $masked->participantName);
        self::assertNull($masked->playerId);
        self::assertNull($masked->playerName);
        self::assertSame('de', $masked->playerCountry?->name);
        self::assertTrue($masked->isPrivate);

        // She herself sees her profile; her numbers stay masked like before
        $own = $privateRow(PlayerFixture::PLAYER_PRIVATE);
        self::assertSame(PlayerFixture::PLAYER_PRIVATE, $own->playerId);
        self::assertSame('Jane Smith', $own->playerName);
        self::assertSame('us', $own->playerCountry?->name);
        self::assertTrue($own->isPrivate);
    }

    public function testSoftDeletedParticipantsExcludedFromPublicQueries(): void
    {
        $connected = $this->getCompetitionParticipants->getConnectedParticipants(
            CompetitionFixture::COMPETITION_WJPC_2024,
        );

        $notConnected = $this->getCompetitionParticipants->getNotConnectedParticipants(
            CompetitionFixture::COMPETITION_WJPC_2024,
        );

        $allIds = array_merge(
            array_map(fn ($p) => $p->participantId, $connected),
            array_map(fn ($p) => $p->id, $notConnected),
        );

        self::assertNotContains(
            CompetitionParticipantFixture::PARTICIPANT_DELETED,
            $allIds,
            'Soft-deleted participant should not appear in public queries',
        );
    }
}
