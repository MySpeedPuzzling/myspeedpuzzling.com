<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\FormData\OnlineRoundSettingsFormData;
use SpeedPuzzling\Web\FormType\OnlineRoundSettingsFormType;
use SpeedPuzzling\Web\Message\SetUpOnlineTimingForRounds;
use SpeedPuzzling\Web\Query\GetSeriesOnlineTiming;
use SpeedPuzzling\Web\Repository\CompetitionSeriesRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\OnlineTimingSetUp;
use SpeedPuzzling\Web\Results\SeriesOnlineTimingDate;
use SpeedPuzzling\Web\Results\SeriesOnlineTimingRound;
use SpeedPuzzling\Web\Security\CompetitionSeriesEditVoter;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundSetUp;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\OnlineSeasonRound;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Online timing for all dates" of an online series (docs/features/online-competitions/venue-parts.md "As built: season"):
 * the settings once, then the coming dates with their rounds ticked (SetUpOnlineTimingForRounds - all or nothing). The
 * rounds left alone say why. Every answer to the form is a redirect or a 422.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class SeriesOnlineTimingController extends AbstractController
{
    public const string ROUNDS_FIELD = 'rounds';
    private const int LEFT_ALONE_NAMED = 5;

    public function __construct(
        readonly private CompetitionSeriesRepository $competitionSeriesRepository,
        readonly private GetSeriesOnlineTiming $getSeriesOnlineTiming,
        readonly private OnlineRoundRepository $onlineRoundRepository,
        readonly private OnlineRoundSetUp $onlineRoundSetUp,
        readonly private LiveVideoSettings $liveVideoSettings,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-serie/{seriesId}/casomira',
            'en' => '/en/online-series/{seriesId}/timing',
            'es' => '/es/online-series/{seriesId}/timing',
            'ja' => '/ja/online-series/{seriesId}/timing',
            'fr' => '/fr/online-series/{seriesId}/timing',
            'de' => '/de/online-series/{seriesId}/timing',
        ],
        name: 'series_online_timing',
        requirements: ['seriesId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $seriesId): Response
    {
        $series = $this->competitionSeriesRepository->get($seriesId);
        $this->denyAccessUnlessGranted(CompetitionSeriesEditVoter::COMPETITION_SERIES_EDIT, $seriesId);

        // The page is not linked from a rejected series
        if ($series->isRejected()) {
            throw $this->createNotFoundException();
        }

        $seriesId = $series->id->toString();
        $pageUrl = $this->generateUrl('series_online_timing', ['seriesId' => $seriesId]);
        $videoAvailable = $this->liveVideoSettings->isAvailable();
        $hasVenue = $this->onlineRoundSetUp->hasVenue($series->organization);
        // A season has one setting: the rest of it is proposed what its last round got
        $lastSetUp = $this->onlineRoundRepository->lastSetUpOfSeries($seriesId);
        $form = $this->createForm(
            OnlineRoundSettingsFormType::class,
            $lastSetUp !== null ? OnlineRoundSettingsFormData::fromOnlineRound($lastSetUp) : OnlineRoundSettingsFormData::proposed($hasVenue),
            ['action' => $pageUrl, 'video_available' => $videoAvailable, 'has_venue' => $hasVenue],
        );
        $form->handleRequest($request);

        $sent = array_values(array_unique(array_map(strtolower(...), array_filter($request->request->all(self::ROUNDS_FIELD), is_string(...)))));
        $dates = $this->getSeriesOnlineTiming->comingDates($seriesId, $sent);
        $error = null;

        if ($form->isSubmitted()) {
            $selected = $this->roundsOfDates($dates, $sent);

            if ($sent === []) {
                $error = $this->translator->trans('online_rounds.season.error.none_ticked');
            } elseif (count(array_merge(...array_values($selected))) !== count($sent)) {
                // One of them is gone, or was never of this series
                $error = $this->translator->trans('online_rounds.season.error.changed');
            } elseif (count($selected) > SetUpOnlineTimingForRounds::MAX_DATES) {
                $error = $this->translator->trans('online_rounds.season.error.too_many', ['%count%' => SetUpOnlineTimingForRounds::MAX_DATES]);
            } elseif ($form->isValid()) {
                $data = $form->getData();
                assert($data->cameraMode !== null && $data->confirmation !== null && $data->detectionMode !== null);
                assert($data->unfinishedMeasure !== null && $data->missingPieceRule !== null && $data->unofficialDays !== null);
                $profile = $this->retrieveLoggedUserProfile->getProfile();
                assert($profile !== null);

                try {
                    $result = $this->messageBus->dispatch(new SetUpOnlineTimingForRounds(
                        seriesId: $seriesId,
                        actingPlayerId: $profile->playerId,
                        roundIds: $selected,
                        cameraMode: $data->cameraMode,
                        confirmation: $data->confirmation,
                        detectionMode: $data->detectionMode,
                        unfinishedMeasure: $data->unfinishedMeasure,
                        missingPieceRule: $data->missingPieceRule,
                        videoEnabled: $videoAvailable && $data->videoEnabled,
                        participantsSeeEachOther: $videoAvailable && $data->participantsSeeEachOther,
                        publishesItself: $data->publishesItself,
                        unofficialDays: $data->unofficialDays,
                        asksReady: $data->asksReady,
                    ))->last(HandledStamp::class)?->getResult();
                    assert($result instanceof OnlineTimingSetUp);

                    $this->addFlash($result->rounds > 0 ? 'success' : 'info', $this->saidAbout($result));

                    return $this->redirect($pageUrl, Response::HTTP_SEE_OTHER);
                } catch (CompetitionRoundNotFound) {
                    $error = $this->translator->trans('online_rounds.season.error.changed');
                }
            }
        }

        $free = array_values(array_filter($dates, static fn (SeriesOnlineTimingDate $date): bool => $date->hasFreeRound()));
        $shown = array_slice($free, 0, SetUpOnlineTimingForRounds::MAX_DATES);

        $response = $this->render('online_rounds/season.html.twig', [
            'form' => $form,
            'series' => $series,
            'dates' => $shown,
            'later_dates' => count($free) - count($shown),
            'settled_dates' => array_values(array_filter($dates, static fn (SeriesOnlineTimingDate $date): bool => $date->hasFreeRound() === false)),
            // Everything is proposed at first; a refused form comes back as it was sent
            'ticked' => $form->isSubmitted() ? $sent : $this->freeRoundIds($shown),
            // Whose settings are proposed - a refused form says what was sent
            'same_as' => $form->isSubmitted() ? null : $lastSetUp?->round,
            'error' => $error,
        ], new Response(status: $error !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * @param list<SeriesOnlineTimingDate> $dates
     * @param list<string> $sent
     *
     * @return array<string, list<string>> event id => its sent rounds
     */
    private function roundsOfDates(array $dates, array $sent): array
    {
        $selected = [];

        foreach ($dates as $date) {
            $rounds = array_values(array_filter(
                array_map(static fn (SeriesOnlineTimingRound $round): string => $round->id, $date->rounds),
                static fn (string $roundId): bool => in_array($roundId, $sent, true),
            ));

            if ($rounds !== []) {
                $selected[$date->competitionId] = $rounds;
            }
        }

        return $selected;
    }

    /**
     * @param list<SeriesOnlineTimingDate> $dates
     *
     * @return list<string>
     */
    private function freeRoundIds(array $dates): array
    {
        $ids = [];

        foreach ($dates as $date) {
            foreach ($date->rounds as $round) {
                if ($round->state === OnlineSeasonRound::Free) {
                    $ids[] = $round->id;
                }
            }
        }

        return $ids;
    }

    private function saidAbout(OnlineTimingSetUp $result): string
    {
        $sentences = [$this->translator->trans('online_rounds.season.flash.set_up', ['%count%' => $result->rounds])];

        if ($result->leftAlone !== []) {
            $named = implode('; ', array_slice($result->leftAlone, 0, self::LEFT_ALONE_NAMED));
            $sentences[] = $this->translator->trans('online_rounds.season.flash.left_alone', [
                '%count%' => count($result->leftAlone),
                // The page lists them all with the reason
                '%rounds%' => count($result->leftAlone) > self::LEFT_ALONE_NAMED ? $named . '; …' : $named,
            ]);
        }

        if ($result->linksGiven > 0) {
            $sentences[] = $this->translator->trans('online_rounds.season.flash.links', ['%count%' => $result->linksGiven]);
        }

        return implode(' ', $sentences);
    }
}
