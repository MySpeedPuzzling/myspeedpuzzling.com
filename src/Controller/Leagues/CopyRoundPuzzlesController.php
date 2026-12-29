<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use DateTimeImmutable;
use DateTimeZone;
use IntlListFormatter;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionRoundPuzzle;
use SpeedPuzzling\Web\Exceptions\PuzzleCopyRefused;
use SpeedPuzzling\Web\Exceptions\PuzzleHiddenByHand;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\RoundPuzzleFormatRefused;
use SpeedPuzzling\Web\Exceptions\SecretPuzzlesWouldBeRevealed;
use SpeedPuzzling\Web\Message\CopyRoundPuzzlesToNights;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Results\LeagueManage\PuzzleCopyNight;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\EventsPage\EventsPageDates;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\PuzzleCopyNights;
use SpeedPuzzling\Web\Services\OfficialResultsLiveUpdates;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\RoundWeekOf;
use SpeedPuzzling\Web\Services\SecretPuzzleKeptMessage;
use SpeedPuzzling\Web\Value\NightForPuzzles;
use SpeedPuzzling\Web\Value\PuzzleCopyEffect;
use SpeedPuzzling\Web\Value\RoundPuzzleLabel;
use SpeedPuzzling\Web\Value\RoundPuzzleSet;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Copy these puzzles to other nights" of a league night (docs/features/leagues/puzzle-plan.md "One night's puzzles on
 * others"): the nights that may take them (PuzzleCopyNights), what each has now and what would happen to it. What the
 * page showed is sent along, so a night changed since refuses the whole copy instead of losing somebody's work.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CopyRoundPuzzlesController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly CompetitionRoundRepository $competitionRoundRepository,
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly PuzzleCopyNights $puzzleCopyNights,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly SecretPuzzleKeptMessage $secretPuzzleKeptMessage,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly OfficialResultsLiveUpdates $officialResultsLiveUpdates,
        private readonly EventsPageDates $eventsPageDates,
        private readonly RoundWeekOf $roundWeekOf,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-puzzli-kola/{roundId}/kopirovat',
            'en' => '/en/manage-round-puzzles/{roundId}/copy',
            'es' => '/es/manage-round-puzzles/{roundId}/copy',
            'ja' => '/ja/manage-round-puzzles/{roundId}/copy',
            'fr' => '/fr/manage-round-puzzles/{roundId}/copy',
            'de' => '/de/manage-round-puzzles/{roundId}/copy',
        ],
        name: 'copy_round_puzzles',
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $roundId): Response
    {
        $round = $this->competitionRoundRepository->get($roundId);
        $roundId = $round->id->toString();
        $competitionId = $round->competition->id->toString();
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);

        $viewerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        assert($viewerId !== null);

        if ($request->isMethod('POST') === false) {
            return $this->page($round, $viewerId);
        }

        if ($this->isCsrfTokenValid('copy-round-puzzles-' . $roundId, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $ticked = array_values(array_unique(array_map(strtolower(...), array_filter($request->request->all('nights'), is_string(...)))));

        if ($ticked === []) {
            return $this->page($round, $viewerId, [], $this->translator->trans('event_manage.copy_puzzles.submit', ['%count%' => 0]));
        }

        $seen = array_filter($request->request->all('seen'), is_string(...));
        $nights = $this->puzzleCopyNights->of($round, $viewerId);
        $chosen = array_values(array_intersect_key($nights, array_fill_keys($ticked, true)));

        try {
            // A ticked night that is not among them any more: started, a result, no longer theirs
            if ($chosen === [] || count($chosen) !== count($ticked)) {
                throw new PuzzleCopyRefused(PuzzleCopyRefused::CHANGED);
            }

            $this->messageBus->dispatch(new CopyRoundPuzzlesToNights(
                $roundId,
                $competitionId,
                $request->request->getString('seen_here'),
                array_map(static fn (PuzzleCopyNight $night): NightForPuzzles => new NightForPuzzles($night->roundId, $night->competitionId, $seen[$night->roundId] ?? ''), $chosen),
                $viewerId,
            ));
        } catch (PuzzleCopyRefused $refused) {
            // Still secret here: the page itself says so instead of the list
            return $this->page(null, $viewerId, $ticked, $this->reason($refused, $nights), $seen, $roundId);
        } catch (PuzzleIsStillSecret $secret) {
            return $this->page(null, $viewerId, $ticked, $secret->keptBy !== null
                ? $this->secretPuzzleKeptMessage->forViewer($secret->keptBy, $viewerId)
                : $this->translator->trans('secret_puzzle.kept_by_night.not_yours'), $seen, $roundId);
        } catch (PuzzleHiddenByHand | SecretPuzzlesWouldBeRevealed) {
            return $this->page(null, $viewerId, $ticked, $this->translator->trans('secret_puzzle.kept_by_night.not_yours'), $seen, $roundId);
        } catch (RoundPuzzleFormatRefused $refused) {
            return $this->page(null, $viewerId, $ticked, $this->translator->trans($refused->translationKey(), $refused->translationParameters()), $seen, $roundId);
        }

        // Open screens of the nights, and the leagues' public pages ("Puzzles this season")
        foreach ($chosen as $night) {
            $this->officialResultsLiveUpdates->puzzlesRevealed($night->roundId);
        }

        foreach (array_unique(array_merge(...array_map(static fn (PuzzleCopyNight $night): array => $night->leagueIds, $chosen))) as $leagueId) {
            $this->leagueLiveUpdates->changed($leagueId);
        }

        $this->addFlash('success', $this->translator->trans('event_manage.copy_puzzles.done', ['%count%' => count($chosen)]));

        return $this->redirectToRoute('manage_round_puzzles', ['roundId' => $roundId], Response::HTTP_SEE_OTHER);
    }

    /**
     * @param null|CompetitionRound $round null = read it again: a refused message cleared the entity manager
     * @param null|list<string> $ticked null = the page opens: only empty nights of the same week
     * @param array<array-key, string> $seen what the refused page showed of each night - one changed since loses its tick
     */
    private function page(null|CompetitionRound $round, string $viewerId, null|array $ticked = null, null|string $error = null, array $seen = [], string $roundId = ''): Response
    {
        $round ??= $this->competitionRoundRepository->get($roundId);
        $nights = $this->puzzleCopyNights->of($round, $viewerId);
        $choices = array_filter($nights, static fn (PuzzleCopyNight $night): bool => $night->effect !== PuzzleCopyEffect::Nothing);
        $rows = RoundPuzzleLabel::sort(
            array_values($round->roundPuzzles->toArray()),
            static fn (CompetitionRoundPuzzle $row): array => [$row->position, $row->id->toString()],
        );

        $response = $this->render('event_manage/copy_round_puzzles.html.twig', [
            'competition' => $this->getCompetitionEvents->byId($round->competition->id->toString()),
            'round' => $round,
            'puzzles' => $rows,
            'seen_here' => RoundPuzzleSet::ofRound($round)->signature(),
            'secret' => $this->secret($rows),
            'nights' => array_values($choices),
            'titles' => array_map($this->title(...), $choices),
            'ticked' => array_values(array_map(
                static fn (PuzzleCopyNight $night): string => $night->roundId,
                array_filter($choices, static fn (PuzzleCopyNight $night): bool => $ticked === null
                    ? $night->tickedAtFirst()
                    : in_array($night->roundId, $ticked, true) && ($seen[$night->roundId] ?? '') === $night->puzzles->signature()),
            )),
            'has_already' => count($nights) - count($choices),
            'leagues' => (string) new IntlListFormatter($this->translator->getLocale())->format(array_values(array_unique(array_merge(...array_values(array_map(static fn (PuzzleCopyNight $night): array => $night->leagueNames, $nights)))))),
            'error' => $error,
        ], new Response(status: $error !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    /**
     * Known before anything is ticked: a puzzle still secret on this night, or one the whole site hides - the same rule as
     * its line on the night's Puzzles page (RoundPuzzleStatus) and as the refusal of SetCompetitionRoundPuzzles. One that
     * only another event's own pages keep back has no line there, so nothing is said here: that one is refused on saving.
     *
     * @param list<CompetitionRoundPuzzle> $rows
     */
    private function secret(array $rows): null|string
    {
        $now = $this->clock->now();
        $secretHere = array_find($rows, static fn (CompetitionRoundPuzzle $row): bool => $row->isHiddenAt($now));

        if ($secretHere !== null) {
            return $this->translator->trans('event_manage.copy_puzzles.secret_here', ['%puzzle%' => $secretHere->puzzle->name]);
        }

        return array_any($rows, static fn (CompetitionRoundPuzzle $row): bool => $row->puzzle->isImageHiddenAt($now))
            ? $this->translator->trans('event_manage.copy_puzzles.secret_elsewhere')
            : null;
    }

    /**
     * @param array<string, PuzzleCopyNight> $nights
     */
    private function reason(PuzzleCopyRefused $refused, array $nights): string
    {
        $night = $nights[$refused->roundId ?? ''] ?? null;

        return $this->translator->trans('event_manage.copy_puzzles.' . $refused->reason, [
            '%puzzle%' => $refused->puzzleName ?? '',
            '%night%' => $night !== null ? $this->title($night) : '',
        ]);
    }

    /**
     * "Wed, 21 Oct · Old Mill"
     */
    private function title(PuzzleCopyNight $night): string
    {
        $day = $night->dayKnown
            ? $this->eventsPageDates->format(new DateTimeImmutable($night->startsAt->setTimezone(new DateTimeZone($night->timezone))->format('Y-m-d'), new DateTimeZone('UTC')), 'MMMEd')
            : $this->roundWeekOf->format($night->startsAt, $night->timezone, 'MMMd');

        return $day . ' · ' . $night->place;
    }
}
