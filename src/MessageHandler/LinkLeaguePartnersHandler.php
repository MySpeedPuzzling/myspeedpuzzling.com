<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\LinkLeagueParticipant;
use SpeedPuzzling\Web\Message\LinkLeaguePartners;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueUnlinkedPartner;
use SpeedPuzzling\Web\Results\LeagueManage\LinkedLeaguePartners;
use SpeedPuzzling\Web\Services\Leagues\LeagueReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueTeamsOverview;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Links the partners the teams page lists (LeagueTeamsOverview - the same read, so the page and the write never
 * disagree) through LinkLeagueParticipant, all or none. Writes nothing itself.
 */
#[AsMessageHandler]
readonly final class LinkLeaguePartnersHandler
{
    public function __construct(
        private LeagueReader $leagueReader,
        private LeagueTeamsOverview $leagueTeamsOverview,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueLinkRefused
     * @throws CompetitionParticipantNotFound
     */
    public function __invoke(LinkLeaguePartners $message): LinkedLeaguePartners
    {
        $leagueId = strtolower($message->leagueId);
        $page = $this->leagueTeamsOverview->of($this->leagueReader->organiserView($leagueId, $message->actingPlayerId), $message->actingPlayerId);
        [$linked, $leftOut] = $message->chosen === null
            ? [$page->partnersToLink(), $page->partnersLeftOut()]
            : self::chosen($page->partners, $message->chosen);

        if ($message->dryRun === false) {
            foreach ($linked as $partner) {
                foreach ($partner->participantIds as $participantId) {
                    $this->messageBus->dispatch(new LinkLeagueParticipant(
                        leagueId: $leagueId,
                        participantId: $participantId,
                        entrantId: $partner->entrantId,
                        substitute: $message->substitute,
                        via: $message->via,
                        actingPlayerId: $message->actingPlayerId,
                    ));
                }
            }
        }

        return new LinkedLeaguePartners($message->dryRun, $linked, $leftOut);
    }

    /**
     * Those of the partners the organiser chose - a person's participants they did not see stay unlinked.
     *
     * @param list<LeagueUnlinkedPartner> $partners
     * @param list<array{participantId: string, entrantId: string}> $pairs
     *
     * @return array{list<LeagueUnlinkedPartner>, list<LeagueUnlinkedPartner>} linked, left out
     */
    private static function chosen(array $partners, array $pairs): array
    {
        $chosen = [];

        foreach ($pairs as $pair) {
            $chosen[strtolower($pair['entrantId'])][strtolower($pair['participantId'])] = true;
        }

        $linked = [];
        $leftOut = [];

        foreach ($partners as $partner) {
            $participantIds = array_values(array_filter($partner->participantIds, static fn (string $id): bool => isset($chosen[$partner->entrantId][$id])));

            if ($participantIds === []) {
                continue;
            }

            if ($partner->canBeLinked()) {
                $linked[] = new LeagueUnlinkedPartner($partner->entrantId, $participantIds, $partner->name);
            } else {
                $leftOut[] = $partner;
            }
        }

        return [$linked, $leftOut];
    }
}
