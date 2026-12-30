<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Closure;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetRarestAchievements;
use SpeedPuzzling\Web\Query\GetXpLeaderboard;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\ProgressBoard;
use SpeedPuzzling\Web\Results\ProgressBoardRow;
use SpeedPuzzling\Web\Services\CountryFilterOptions;
use SpeedPuzzling\Web\Services\RememberedPages;
use SpeedPuzzling\Web\Services\RequestedKeptRows;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\Xp\XpFeatureGate;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\FilterPill;
use SpeedPuzzling\Web\Value\KarmaGroup;
use SpeedPuzzling\Web\Value\KarmaPeriod;
use SpeedPuzzling\Web\Value\XpBoardPeriod;
use SpeedPuzzling\Web\Value\KeptRows;
use SpeedPuzzling\Web\Value\LeaderboardPosition;
use SpeedPuzzling\Web\Value\LeaderboardWindow;
use SpeedPuzzling\Web\Value\ProgressLeaderboardTab;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Progression leaderboards (docs/features/xp-levels/launch-2026-10.md, "Leaderboards"): a page of its own per board
 * (ProgressLeaderboardTab - Level, Achievement Points, Karma: each its own URL, title and canonical, next to the Times
 * ladders; the old /players/xp-leaderboard?tab= URLs redirect, LegacyXpLeaderboardRedirectController), the shared
 * leaderboard row. "Where am I" like the puzzle page
 * (docs/features/xp-levels/ux-polish/design-spec.md §4): the top rows, a gap row, the viewer's own row with two
 * neighbours each side, "Show more" after the last row shown (LeaderboardWindow) - one window statement per request.
 *
 * A plain page, not a Live Component: the filters already are a GET form, and the gap row / "Show more" are GET forms
 * too (buttons - crawlers do not submit them) aimed at a Turbo Frame around the list, so the page keeps its scroll
 * position and the revealed rows live only in the request that asked for them.
 */
final class ProgressLeaderboardController extends AbstractController
{
    // The most rows a revealed window may ask for - a bound for hand-made URLs, far above what anybody taps to
    private const int MAX_ROWS = 10_000;

    public function __construct(
        readonly private GetXpLeaderboard $getXpLeaderboard,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private XpFeatureGate $xpFeatureGate,
        readonly private ClockInterface $clock,
        readonly private GetRarestAchievements $getRarestAchievements,
        readonly private RequestedKeptRows $requestedKeptRows,
        readonly private RememberedPages $rememberedPages,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/zebricek/uroven',
            'en' => '/en/ladder/level',
            'es' => '/es/escalera/nivel',
            'ja' => '/ja/リーダーボード/レベル',
            'fr' => '/fr/classement/niveau',
            'de' => '/de/rangliste/level',
        ],
        name: 'level_leaderboard',
        defaults: ['tab' => 'xp'],
    )]
    #[Route(
        path: [
            'cs' => '/zebricek/body-za-uspechy',
            'en' => '/en/ladder/achievement-points',
            'es' => '/es/escalera/puntos-de-logro',
            'ja' => '/ja/リーダーボード/実績ポイント',
            'fr' => '/fr/classement/points-de-succes',
            'de' => '/de/rangliste/erfolgspunkte',
        ],
        name: 'achievement_points_leaderboard',
        defaults: ['tab' => 'achievement-points'],
    )]
    #[Route(
        path: [
            'cs' => '/zebricek/karma',
            'en' => '/en/ladder/karma',
            'es' => '/es/escalera/karma',
            'ja' => '/ja/リーダーボード/カルマ',
            'fr' => '/fr/classement/karma',
            'de' => '/de/rangliste/karma',
        ],
        name: 'karma_leaderboard',
        defaults: ['tab' => 'karma'],
    )]
    public function __invoke(Request $request): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($this->xpFeatureGate->isVisibleFor($profile) === false) {
            throw $this->createNotFoundException();
        }

        // The board is the route (its own URL), never a query parameter
        $tab = ProgressLeaderboardTab::from($request->attributes->getString('tab'));

        // "Remember my filters", a switch per board: read from here on as if the address had said them
        $list = $tab === ProgressLeaderboardTab::Xp ? 'level' : $tab->value;
        $original = $request;
        $request = $this->rememberedPages->asked($request, $list);

        $country = CountryCode::fromCode($request->query->getString('country'))?->name;

        $favoritesOnly = $request->query->getBoolean('favorites') && $profile !== null;
        // The favorites board is "me and the people I follow" - the viewer is on it too
        $favoriteIds = $favoritesOnly ? array_values(array_unique([...array_values($profile->favoritePlayers), $profile->playerId])) : null;

        // Karma (docs/features/karma.md): filtered by kind and period
        $karmaGroup = KarmaGroup::tryFrom($request->query->getString('kind'));
        $karmaPeriod = KarmaPeriod::tryFrom($request->query->getString('period')) ?? KarmaPeriod::AllTime;
        // Level: all time or this month (XpBoardPeriod)
        $xpPeriod = $tab === ProgressLeaderboardTab::Xp ? (XpBoardPeriod::tryFrom($request->query->getString('period')) ?? XpBoardPeriod::AllTime) : XpBoardPeriod::AllTime;

        /*
         * The rows revealed by the gap row and "Show more" (design-spec §4). They belong to the list they were revealed
         * on: the buttons' GET forms carry them with the list's filters, the filter form never does - another filter
         * starts from the top rows and the viewer's neighbours again.
         */
        $revealed = $request->query->has('limit') || $request->query->has('below') || $request->query->has('above');
        // ... and Back asks for them again (assets/kept_rows.js), the page's own request without them
        $listKey = implode('|', [$tab->value, $country ?? '', $favoritesOnly ? 'favorites' : '', $karmaGroup->value ?? '', $karmaPeriod->value, $xpPeriod->value]);
        $kept = $revealed ? null : $this->requestedKeptRows->of('progress-board');
        $kept = $kept?->list === $listKey ? $kept : null;
        $requested = LeaderboardWindow::board(
            totalRows: 0,
            ownPosition: null,
            limitAsked: $request->query->has('limit') ? min(self::MAX_ROWS, $request->query->getInt('limit')) : $kept?->rows,
            belowOwnRowAsked: $request->query->has('below') ? min(self::MAX_ROWS, $request->query->getInt('below')) : $kept?->below,
            aboveOwnRowAsked: $request->query->has('above') ? min(self::MAX_ROWS, $request->query->getInt('above')) : $kept?->above,
        );

        $loginRequired = $tab->requiresLogin() && $profile === null;
        $board = $loginRequired ? null : $this->getXpLeaderboard->board(
            tab: $tab,
            window: $requested,
            country: $country,
            favoritePlayerIds: $favoriteIds,
            viewerPlayerId: $profile?->playerId,
            karmaGroup: $tab === ProgressLeaderboardTab::Karma ? $karmaGroup : null,
            karmaSince: $tab === ProgressLeaderboardTab::Karma ? $karmaPeriod->since($this->clock->now()) : null,
            xpSince: $xpPeriod->since($this->clock->now()),
        );

        $window = LeaderboardWindow::board(
            totalRows: $board->total ?? 0,
            ownPosition: $board?->ownPosition,
            limitAsked: $requested->limit(),
            belowOwnRowAsked: $requested->belowOwnRow(),
            aboveOwnRowAsked: $requested->aboveOwnRow(),
        );

        $ownRow = $board?->ownRow();
        $position = $board !== null && $ownRow !== null
            ? LeaderboardPosition::describe(
                rank: $ownRow->rank,
                total: $board->total,
                ownValue: $ownRow->value,
                milestoneValues: $board->milestoneValues(),
                higherIsBetter: true,
            )
            : null;

        // The list's own query parameters - what the gap row and "Show more" carry along with the next window
        $listParams = [
            'country' => $country,
            'favorites' => $favoritesOnly ? 1 : null,
            'kind' => $tab === ProgressLeaderboardTab::Karma ? $karmaGroup?->value : null,
            'period' => match (true) {
                $tab === ProgressLeaderboardTab::Karma && $karmaPeriod !== KarmaPeriod::AllTime => $karmaPeriod->value,
                $xpPeriod !== XpBoardPeriod::AllTime => $xpPeriod->value,
                default => null,
            },
        ];

        $address = fn (array $changed): string => $this->generateUrl($request->attributes->getString('_route'), array_filter([...$listParams, ...$changed], static fn (mixed $value): bool => $value !== null));
        $countryOptions = CountryFilterOptions::fromCodes($this->getXpLeaderboard->countries(), $request->getLocale());

        $entries = $board !== null ? $this->entries($board, $window) : [];

        // Achievement Points: each shown row's rarest achievement - one statement for the rows on screen
        $rarestAchievements = $tab === ProgressLeaderboardTab::AchievementPoints
            ? $this->getRarestAchievements->ofPlayers(array_map(static fn (array $entry): string => $entry['row']->playerId, $entries))
            : [];

        $response = $this->render('xp_leaderboard.html.twig', [
            'tab' => $tab,
            'entries' => $entries,
            'revealed_now' => $this->revealedNow($request->query->getString('focus'), $entries, $window),
            'not_on_board' => $ownRow === null && $loginRequired === false ? $this->notOnBoard($tab, $profile, $country, $tab === ProgressLeaderboardTab::Karma && ($karmaGroup !== null || $karmaPeriod !== KarmaPeriod::AllTime), $xpPeriod !== XpBoardPeriod::AllTime) : null,
            'window' => $window,
            'kept_rows' => KeptRows::ofBoard($listKey, $window)?->attribute('progress-board'),
            'position' => $position,
            'own_row' => $ownRow,
            'list_params' => $listParams,
            'gap_window' => $window->revealGap(),
            'gap_above_window' => $window->revealGapAbove(),
            'more_window' => $window->showMore(),
            'login_required' => $loginRequired,
            'countries' => $countryOptions,
            'filter_pills' => $this->filterPills($tab === ProgressLeaderboardTab::Karma, $karmaGroup, CountryCode::fromCode($country), $request->getLocale(), $favoritesOnly, $profile !== null, $address),
            'remembered' => $loginRequired ? null : $this->rememberedPages->page($original, $request, $list, $listParams, $address([]), [$this->generateUrl($tab->routeName())]),
            'filters_clear_url' => $address(['kind' => null, 'country' => null, 'favorites' => null]),
            'selected_country' => $country,
            'favorites_only' => $favoritesOnly,
            'karma_group' => $karmaGroup,
            'karma_period' => $karmaPeriod,
            'xp_period' => $xpPeriod,
            'karma_filtered' => $tab === ProgressLeaderboardTab::Karma && ($karmaGroup !== null || $karmaPeriod !== KarmaPeriod::AllTime),
            'viewer' => $profile,
            'rarest_achievements' => $rarestAchievements,
        ]);

        if ($revealed) {
            // Crawlers never submit the buttons' forms - should a revealed state still get out, it is no page of its own
            $response->headers->set('X-Robots-Tag', 'noindex, follow');
        }

        return $response;
    }

    /**
     * @param Closure(array<string, null|string|int>): string $address of this list with these parameters changed
     * @return list<FilterPill>
     */
    private function filterPills(bool $hasKinds, null|KarmaGroup $kind, null|CountryCode $country, string $locale, bool $favoritesOnly, bool $isSignedIn, Closure $address): array
    {
        $pills = [];

        if ($hasKinds) {
            $pills[] = $kind === null
                ? FilterPill::opens('kind', 'thumb', 'karma.leaderboard.kind_label')
                : FilterPill::chosen('kind', 'thumb', 'karma.kind_filter.' . $kind->value, removeUrl: $address(['kind' => null]));
        }

        $pills[] = $country === null
            ? FilterPill::opens('country', 'country', 'ladder.country')
            : FilterPill::chosen('country', 'country', $country->localizedName($locale), isName: true, flag: $country->name, removeUrl: $address(['country' => null]));

        if ($isSignedIn) {
            $pills[] = FilterPill::link('favorites', 'fav', 'xp.leaderboard.favorites_only', $favoritesOnly, $address(['favorites' => $favoritesOnly ? null : 1]));
        }

        return $pills;
    }

    /**
     * Rows a tap on the gap row or "Show more" just revealed (?focus=26-75, 1-based - the buttons send what they reveal):
     * the first of them gets the focus and the range is announced (design-spec §8.4)
     *
     * @param list<array{row: ProgressBoardRow, hidden_before: int}> $entries
     * @return null|array{focus_id: string, from: int, to: int}
     */
    private function revealedNow(string $focus, array $entries, LeaderboardWindow $window): null|array
    {
        if (preg_match('/^(\d+)-(\d+)$/', $focus, $matches) !== 1) {
            return null;
        }

        $from = (int) $matches[1];
        $to = min((int) $matches[2], $window->totalRows);

        foreach ($entries as $entry) {
            if ($entry['row']->position === $from - 1 && $to >= $from) {
                return ['focus_id' => 'board-row-' . $entry['row']->playerId, 'from' => $from, 'to' => $to];
            }
        }

        return null;
    }

    /**
     * Why a signed-in viewer is not on this board, for the one line that says what to do (design-spec §8.4) - checked
     * in the order the boards leave people out. Null when nothing explains it (a list the viewer just is not on).
     */
    private function notOnBoard(ProgressLeaderboardTab $tab, null|PlayerProfile $viewer, null|string $country, bool $karmaFiltered, bool $xpThisMonth): null|string
    {
        if ($viewer === null) {
            return 'guest';
        }

        if ($viewer->isPrivateProfile) {
            return 'private';
        }

        if ($tab === ProgressLeaderboardTab::Karma) {
            if ($viewer->karmaOptedOut) {
                return 'karma_opted_out';
            }
        } elseif ($viewer->experienceSystemOptedOut) {
            return 'experience_opted_out';
        } elseif ($tab === ProgressLeaderboardTab::AchievementPoints && $viewer->achievementsOptedOut) {
            return 'achievements_opted_out';
        }

        if ($tab === ProgressLeaderboardTab::AchievementPoints && $viewer->activeMembership === false) {
            return 'not_member';
        }

        $value = match ($tab) {
            ProgressLeaderboardTab::Xp => $viewer->xpTotal,
            ProgressLeaderboardTab::AchievementPoints => $viewer->achievementPoints,
            ProgressLeaderboardTab::Karma => $viewer->karma,
        };

        if ($value < 1) {
            return $tab->value;
        }

        if ($country !== null && $viewer->countryCode?->name !== $country) {
            return 'other_country';
        }

        return match (true) {
            $karmaFiltered => 'karma_filtered',
            $xpThisMonth => 'xp_month',
            default => null,
        };
    }

    /**
     * The rows the window shows, in list order, each with the rows left out right above it (a gap row there)
     *
     * @return list<array{row: ProgressBoardRow, hidden_before: int}>
     */
    private function entries(ProgressBoard $board, LeaderboardWindow $window): array
    {
        $entries = [];

        foreach ($window->blocks() as $block) {
            $hiddenBefore = $block['hiddenBefore'];

            for ($position = $block['first']; $position <= $block['last']; $position++) {
                $row = $board->rows[$position] ?? null;

                if ($row === null) {
                    continue;
                }

                $entries[] = ['row' => $row, 'hidden_before' => $hiddenBefore];
                $hiddenBefore = 0;
            }
        }

        return $entries;
    }
}
