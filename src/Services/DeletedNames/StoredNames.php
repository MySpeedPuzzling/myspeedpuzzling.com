<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\DeletedNames;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRegistrationNamedPuzzler;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\CompetitionTeamRegistration;
use SpeedPuzzling\Web\Entity\CompetitionTeamWish;
use SpeedPuzzling\Web\Entity\EventImportedResult;
use SpeedPuzzling\Web\Entity\EventResultsSheetTab;
use SpeedPuzzling\Web\Entity\GuestLinkRequest;
use SpeedPuzzling\Web\Entity\GuestRegistration;
use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRequest;
use SpeedPuzzling\Web\Entity\OnlineCheckInRequest;
use SpeedPuzzling\Web\Entity\ParticipantLinkLog;
use SpeedPuzzling\Web\Entity\ParticipantSheetChangeReceipt;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzlingTeamMember;
use SpeedPuzzling\Web\Entity\RoundUnofficialResult;
use SpeedPuzzling\Web\Entity\TableSpot;
use SpeedPuzzling\Web\Entity\WjpcParticipant;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Repository\PuzzleChessGameRepository;
use SpeedPuzzling\Web\Repository\ResultsImportCheckRepository;
use SpeedPuzzling\Web\Repository\StopwatchPersonRepository;
use SpeedPuzzling\Web\Results\DeletedNames\NamePlace;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantNameKey;
use SpeedPuzzling\Web\Services\ParticipantLinking\ParticipantLinks;
use SpeedPuzzling\Web\Services\PuzzlingTeamMemberConversion;
use SpeedPuzzling\Web\Value\ParticipantLinkAction;
use SpeedPuzzling\Web\Value\ParticipantNames\NameInText;
use SpeedPuzzling\Web\Value\ParticipantNames\NamePlaceKind;
use SpeedPuzzling\Web\Value\TeamComposition;

/**
 * Deletes a person's name from the places it is stored in, one way per NamePlaceKind (docs/features/competitions-management/
 * hidden-names.md "Deleting a name"). Called by DeletePersonNameHandler only - inside its transaction, under its locks.
 */
readonly final class StoredNames
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ParticipantLinks $participantLinks,
        private LeagueRankingRepository $rankingRepository,
        private ResultsImportCheckRepository $checkRepository,
        private DeletedNamesInResultsSheet $deletedNamesInResultsSheet,
        private PuzzlingTeamMemberConversion $teamMemberConversion,
        private NamesInKeptCopies $namesInKeptCopies,
        private StopwatchPersonRepository $stopwatchPersonRepository,
        private PuzzleChessGameRepository $puzzleChessGameRepository,
    ) {
    }

    /**
     * @param list<NamePlace> $places
     */
    public function delete(
        array $places,
        NameInText $name,
        string $deletedNameKey,
        string $deletedName,
        Player $by,
        DateTimeImmutable $now,
        bool $everyPartnerIsThem,
    ): void {
        $withoutName = static fn (string $text): string => $name->replacedIn($text, $deletedName);
        $participantIds = [];
        $competitionIds = [];
        $partners = [];
        $tabs = [];

        foreach ($places as $place) {
            if ($place->competitionId !== null) {
                $competitionIds[$place->competitionId] = true;
            }

            switch ($place->kind) {
                case NamePlaceKind::Participant:
                    $participantIds[] = $place->id;
                    $this->participant($this->find(CompetitionParticipant::class, $place), $deletedNameKey, $deletedName, $by, $now);
                    break;

                case NamePlaceKind::Team:
                    $team = $this->find(CompetitionTeam::class, $place);
                    $team->rename(mb_substr($withoutName((string) $team->name), 0, CompetitionTeam::NAME_MAX_LENGTH));
                    break;

                case NamePlaceKind::PartnerOnResults:
                    $partners[] = $this->find(PuzzlingTeamMember::class, $place);
                    break;

                case NamePlaceKind::ImportedResult:
                    $imported = $this->find(EventImportedResult::class, $place);
                    $tabs[] = $imported->tab;
                    $this->importedResult($imported, $withoutName);
                    break;

                case NamePlaceKind::UnofficialResult:
                    $this->find(RoundUnofficialResult::class, $place)->deleteName($withoutName);
                    break;

                case NamePlaceKind::Ranking:
                    $this->ranking($place->id, $name, $deletedName);
                    break;

                case NamePlaceKind::LeagueEntrant:
                    $this->find(LeagueEntrant::class, $place)->deleteName($withoutName);
                    break;

                case NamePlaceKind::GuestRegistration:
                    // The address and the link they registered with are nothing without them
                    $this->entityManager->remove($this->find(GuestRegistration::class, $place));
                    break;

                case NamePlaceKind::NamedInGuestRegistration:
                    // Somebody else's registration, who wrote them down: only the name goes, before the confirmation takes it along
                    $this->find(GuestRegistration::class, $place)->deleteNameOfSomebodyElse($withoutName);
                    break;

                case NamePlaceKind::NamedAtRegistration:
                    $this->find(CompetitionRegistrationNamedPuzzler::class, $place)->deleteName($deletedName);
                    break;

                case NamePlaceKind::AskedForInTeam:
                    $this->find(CompetitionTeamWish::class, $place)->deleteName($deletedName);
                    break;

                case NamePlaceKind::WaitingTeam:
                    $this->find(CompetitionTeamRegistration::class, $place)->deleteName($withoutName);
                    break;

                case NamePlaceKind::CheckIn:
                    $this->find(OnlineCheckInRequest::class, $place)->deleteName($withoutName, $place->isTheirs ? $deletedName : null);
                    break;

                case NamePlaceKind::AdvanceRequest:
                    $this->find(OnlineAdvanceRequest::class, $place)->deleteName($deletedName);
                    break;

                case NamePlaceKind::TableSpot:
                    $this->find(TableSpot::class, $place)->assignManualName($deletedName);
                    break;

                case NamePlaceKind::GuestLinkRequest:
                    $this->find(GuestLinkRequest::class, $place)->deleteName($deletedName, TeamComposition::guestMemberKey($deletedName));
                    break;

                case NamePlaceKind::Stopwatch:
                    ($this->stopwatchPersonRepository->find($place->id) ??
                    throw self::isGone($place))->deleteName($deletedName);
                    break;

                case NamePlaceKind::PuzzleChess:
                    ($this->puzzleChessGameRepository->findPerson($place->id) ??
                    throw self::isGone($place))->deleteName($deletedName);
                    break;

                case NamePlaceKind::ChampionshipList:
                    $this->find(WjpcParticipant::class, $place)->deleteName($deletedName);
                    break;
            }
        }

        // Also a row of the organiser's sheet that was never imported
        $this->resultsSheets([...$tabs, ...$this->entityManager->getRepository(EventResultsSheetTab::class)->findBy(['competition' => array_keys($competitionIds)])], $withoutName);

        // The unlinking above wrote its own row of the log with the name, so the log and the statements below come after it
        $this->entityManager->flush();

        foreach ($this->entityManager->getRepository(ParticipantLinkLog::class)->findBy(['participantId' => $participantIds]) as $log) {
            $log->deleteParticipantName($deletedName);
        }

        foreach ($this->entityManager->getRepository(ParticipantSheetChangeReceipt::class)->findBy(['competition' => array_keys($competitionIds)]) as $receipt) {
            $receipt->deleteName($withoutName, $participantIds);
        }

        $this->entityManager->flush();

        foreach ($partners as $partner) {
            $this->teamMemberConversion->deleteGuestName($partner->team->id->toString(), $partner->memberKey, $deletedName);
        }

        if ($partners !== [] && $everyPartnerIsThem) {
            $this->namesInKeptCopies->replace(array_values(array_unique(array_map(static fn (PuzzlingTeamMember $partner): string => (string) $partner->guestName, $partners))), $deletedName);
        }
    }

    private function participant(CompetitionParticipant $participant, string $deletedNameKey, string $deletedName, Player $by, DateTimeImmutable $now): void
    {
        $this->participantLinks->participantRemoved($participant, $now);
        $this->participantLinks->unlink($participant, ParticipantLinkAction::Unlinked, $by, $now);

        $registration = $this->entityManager->getRepository(GuestRegistration::class)->findOneBy(['participant' => $participant]);

        if ($registration !== null) {
            $this->entityManager->remove($registration);
        }

        $participant->deleteName($deletedName, $deletedNameKey, $now);
    }

    /**
     * @param \Closure(string): string $withoutName
     */
    private function importedResult(EventImportedResult $first, \Closure $withoutName): void
    {
        $legs = $this->entityManager->getRepository(EventImportedResult::class)->findBy(['tab' => $first->tab, 'teamKey' => $first->teamKey]);

        foreach ($legs as $imported) {
            $team = $imported->solvingTime->puzzlingTeam;
            $written = $imported->name ?? $team->name ?? $imported->teamKey;

            if ($team !== null && $team->name !== null) {
                $team->nameFromEvent($withoutName($team->name));
            }

            $imported->deleteName($withoutName($written), $this->deletedNamesInResultsSheet->keyFor($imported->teamKey));
        }
    }

    /**
     * @param list<EventResultsSheetTab> $tabs
     * @param \Closure(string): string $withoutName
     */
    private function resultsSheets(array $tabs, \Closure $withoutName): void
    {
        $sheets = [];

        foreach ($tabs as $tab) {
            $tab->deleteNameInProblems($withoutName);
            $sheets[$tab->sheet->id->toString()] = $tab->sheet;
        }

        // Each holds the organiser's whole sheet as it was read: "Check sheet" reads it again
        foreach ($sheets as $sheet) {
            foreach ($this->checkRepository->olderThanLatest($sheet, 0) as $check) {
                $this->checkRepository->delete($check);
            }
        }
    }

    private function ranking(string $leagueId, NameInText $name, string $deletedName): void
    {
        $league = $this->rankingRepository->ranking($leagueId);
        $nameKey = ParticipantNameKey::of($deletedName);

        foreach ($this->rankingRepository->points($league) as $line) {
            if ($name->isIn($line->name)) {
                $line->deleteName($deletedName, $nameKey);
            }
        }

        foreach ($this->rankingRepository->people($league) as $person) {
            if ($name->isIn($person->name) || $name->isIn($person->shownName)) {
                $person->deleteName($deletedName);
            }
        }

        foreach ($this->rankingRepository->takenOut($league) as $takenOut) {
            if ($name->isIn($takenOut->name)) {
                $takenOut->deleteName($deletedName, $nameKey);
            }
        }

        foreach ($this->rankingRepository->sharedNames($league) as $sharedName) {
            if ($name->isIn($sharedName->nameKey)) {
                $this->rankingRepository->delete($sharedName);
            }
        }
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function find(string $class, NamePlace $place): object
    {
        return $this->entityManager->find($class, $place->id)
            ?? throw self::isGone($place);
    }

    private static function isGone(NamePlace $place): LogicException
    {
        return new LogicException(sprintf('The place %s was found a moment ago and is gone.', $place->reference()));
    }
}
