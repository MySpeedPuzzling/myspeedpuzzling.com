<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Query\GetCompetitionParticipants;
use SpeedPuzzling\Web\Query\GetUnofficialRoundResults;
use SpeedPuzzling\Web\Results\ConnectedCompetitionParticipant;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\UnofficialResults\UnofficialResultsScene;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * At an online event a name somebody only picked from the list is nobody's proof: the lists open no player card from it
 * (docs/features/players-page/README.md). The bar is CompetitionParticipant::isProvenToBeThePlayers(), in SQL
 * ParticipantLinkProven - they must never disagree.
 */
final class PlayerCardNeedsAProvenLinkTest extends KernelTestCase
{
    private const string PLAYER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string PARTICIPANT = OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN;

    public function testTheListsOpenACardByTheSameBarAsTheEntity(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $host = UnofficialResultsScene::seed($database, ['Added By A Host'], playerId: self::PLAYER, source: 'host');
        $database->executeStatement('UPDATE round_unofficial_result SET participant_id = :participant WHERE id = :id', ['participant' => self::PARTICIPANT, 'id' => $host]);

        $opened = [];

        // Every way of linking (null = from before it was recorded), with the personal link never opened, opened for an
        // earlier connection, and opened for this one
        foreach ([null, ...ParticipantLinkMethod::cases()] as $via) {
            foreach (['never' => null, 'before' => '2026-01-01 10:00:00', 'since' => '2026-01-03 10:00:00'] as $when => $confirmedAt) {
                $database->update(
                    'competition_participant',
                    ['player_id' => self::PLAYER, 'connected_via' => $via?->value, 'connected_at' => '2026-01-02 10:00:00', 'online_link_confirmed_at' => $confirmedAt],
                    ['id' => self::PARTICIPANT],
                );
                $entityManager->clear();
                $participant = $entityManager->find(CompetitionParticipant::class, self::PARTICIPANT);
                self::assertNotNull($participant);
                $proven = $participant->isProvenToBeThePlayers();
                $label = ($via->value ?? 'unrecorded') . ', link opened ' . $when;

                self::assertSame($proven, $this->whosGoing()->opensPlayerCard, 'Who\'s going: ' . $label);
                self::assertSame($proven, self::getContainer()->get(GetUnofficialRoundResults::class)->publicOfRound(UnofficialResultsScene::ROUND, null)[0]->opensPlayerCard, 'Unofficial results: ' . $label);
                $opened[$label] = $proven;
            }
        }

        self::assertFalse($opened['claim, link opened never']);
        self::assertTrue($opened['claim, link opened since']);
        self::assertTrue($opened['organiser, link opened never']);

        // At an event in person the list opens the card of everybody linked, as it links their profile
        $database->update('competition_participant', ['connected_via' => 'claim', 'online_link_confirmed_at' => null], ['id' => self::PARTICIPANT]);
        self::assertFalse($this->whosGoing()->opensPlayerCard);
        $database->executeStatement('UPDATE competition SET is_online = false, series_id = NULL WHERE id = :id', ['id' => UnofficialResultsScene::COMPETITION]);
        self::assertTrue($this->whosGoing()->opensPlayerCard);

        // Not somebody else's: the participant was linked to another player since the host added the result
        $database->update('competition_participant', ['connected_via' => 'organiser', 'player_id' => PlayerFixture::PLAYER_ADMIN], ['id' => self::PARTICIPANT]);
        self::assertFalse(self::getContainer()->get(GetUnofficialRoundResults::class)->publicOfRound(UnofficialResultsScene::ROUND, null)[0]->opensPlayerCard);
    }

    private function whosGoing(): ConnectedCompetitionParticipant
    {
        foreach (self::getContainer()->get(GetCompetitionParticipants::class)->getConnectedParticipants(UnofficialResultsScene::COMPETITION) as $participant) {
            if ($participant->participantId === self::PARTICIPANT) {
                return $participant;
            }
        }

        self::fail('The participant is not on the list.');
    }
}
