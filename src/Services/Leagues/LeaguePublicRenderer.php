<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Query\GetLeaguePublicHead;
use SpeedPuzzling\Web\Results\League\LeaguePart;
use SpeedPuzzling\Web\Results\League\LeaguePublicHead;
use SpeedPuzzling\Web\Results\League\LeaguePublicJson;
use SpeedPuzzling\Web\Results\League\LeaguePublicTables;
use SpeedPuzzling\Web\Results\League\LeagueShown;
use SpeedPuzzling\Web\Services\CompetitionToolkit\CompetitionStandingsLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingPublicRenderer;
use SpeedPuzzling\Web\Value\League\LeaguePartKind;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/**
 * The public league surfaces' shared work (leagues PUB): the head read on every request (404 for a league that is not
 * public - unpublished, or its home not publicly visible), the table part as HTML (guests: once per LeagueSnapshots key
 * and locale; a signed-in viewer: rendered for them - their blocklist and allow list), the guest tables for the embed
 * and the JSON, and the live topics an open page listens to (the league's own and its public events' standings topics).
 */
readonly final class LeaguePublicRenderer
{
    public function __construct(
        private GetLeaguePublicHead $getLeaguePublicHead,
        private LeagueReader $leagueReader,
        private LeaguePublicTablesBuilder $leaguePublicTablesBuilder,
        private LeagueSnapshots $leagueSnapshots,
        private Environment $twig,
        private RankingPublicRenderer $rankingPublicRenderer,
        private LeagueRulesResolver $leagueRulesResolver,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * What a request asks to see of a league shown in parts (side-tables.md): `?table=` and `?round=`, only values the
     * league has - an unknown one is the first part, so nobody fills the guest cache with keys of their own.
     *
     * @param bool $withDivision the page only: `?division=`, the table it opens (LeagueShown)
     */
    public function shown(LeaguePublicHead $head, Request $request, bool $withDivision = false): LeagueShown
    {
        $table = $request->query->all()['table'] ?? null;
        $round = $request->query->all()['round'] ?? null;
        $part = LeagueParts::choose($this->parts($head), is_string($table) ? $table : null);
        $position = is_string($round) && preg_match('/^[1-9]\d{0,2}$/', $round) === 1 ? (int) $round : null;

        return new LeagueShown(
            $part?->key,
            $part?->kind === LeaguePartKind::Everybody && $position <= League::MAX_WEEKS ? $position : null,
            $withDivision ? self::division($head, $request) : null,
        );
    }

    private static function division(LeaguePublicHead $head, Request $request): null|string
    {
        $division = $request->query->all()['division'] ?? null;

        return match (true) {
            $division === LeagueOwnDivision::OVERALL => $division,
            is_string($division) && preg_match('/^[1-9]\d?$/', $division) === 1 && (int) $division <= $head->season->divisions => $division,
            default => null,
        };
    }

    /**
     * @return list<LeaguePart>
     */
    private function parts(LeaguePublicHead $head): array
    {
        // Most leagues set neither: nothing is resolved for them
        if (!isset($head->rules[LeagueRules::SIDE_TABLES]) && !isset($head->rules[LeagueRules::EVERYBODY])) {
            return [];
        }

        $rules = LeagueRules::fromArray($head->rules);

        return LeagueParts::of($rules, $this->leagueRulesResolver->resolve($rules), $head->sides, $head->season->divisions);
    }

    /**
     * @throws LeagueNotFound
     */
    public function publicHeadBySlug(string $slug): LeaguePublicHead
    {
        return self::public($this->getLeaguePublicHead->bySlug($slug));
    }

    /**
     * @throws LeagueNotFound
     */
    public function publicHeadById(string $leagueId): LeaguePublicHead
    {
        return self::public($this->getLeaguePublicHead->byId($leagueId));
    }

    /**
     * The head whether public or not - only for the page's organiser preview (LeagueDetailController decides).
     *
     * @throws LeagueNotFound
     */
    public function headBySlug(string $slug): LeaguePublicHead
    {
        return $this->getLeaguePublicHead->bySlug($slug);
    }

    /**
     * The table part of the organisers' preview of an unpublished league: the public view rendered for them, never
     * through the guest cache (LeagueSnapshots must never hold a league that is not public).
     */
    public function previewTablesHtml(LeaguePublicHead $head, string $viewerPlayerId, bool $all = false, LeagueShown $shown = new LeagueShown()): string
    {
        if ($head->ranking !== null) {
            return $this->rankingPublicRenderer->previewHtml($head, $head->ranking, $viewerPlayerId, $all);
        }

        return $this->render($this->leaguePublicTablesBuilder->build($this->leagueReader->publicView($head->id, $viewerPlayerId, preview: true, part: $shown->table, week: $shown->round)), $head, $viewerPlayerId, $shown->division);
    }

    /**
     * The table part for a viewer (null = a guest - cached and shared).
     *
     * @param bool $all a ranking over time whole, not only its first rows
     */
    public function tablesHtml(LeaguePublicHead $head, string $locale, null|string $viewerPlayerId, bool $all = false, LeagueShown $shown = new LeagueShown()): string
    {
        if ($head->ranking !== null) {
            return $this->rankingPublicRenderer->tableHtml($head, $head->ranking, $locale, $viewerPlayerId, $all);
        }

        if ($viewerPlayerId === null) {
            return $this->leagueSnapshots->guestHtml($head, $locale, fn (): string => $this->render($this->guestTables($head, $shown), $head, division: $shown->division), $shown->cacheKey());
        }

        return $this->render($this->leaguePublicTablesBuilder->build($this->leagueReader->publicView($head->id, $viewerPlayerId, part: $shown->table, week: $shown->round)), $head, $viewerPlayerId, $shown->division);
    }

    /**
     * The guest tables (no viewer: the signed-in user's blocklist and allow list are ignored explicitly) - the embed's.
     */
    public function guestTables(LeaguePublicHead $head, LeagueShown $shown = new LeagueShown()): LeaguePublicTables
    {
        return $this->leaguePublicTablesBuilder->build($this->leagueReader->publicView($head->id, null, asGuest: true, part: $shown->table, week: $shown->round));
    }

    /**
     * The guests' JSON, without the per-request URL and time.
     *
     * @return array<string, mixed>
     */
    public function json(LeaguePublicHead $head, LeagueShown $shown = new LeagueShown()): array
    {
        return $head->ranking !== null
            ? $this->rankingPublicRenderer->json($head, $head->ranking)
            : LeaguePublicJson::of($this->guestTables($head, $shown)->view);
    }

    /**
     * The embed's page: the season's tables or the ranking's first rows, as a guest sees them.
     */
    public function embedHtml(LeaguePublicHead $head, string $theme, LeagueShown $shown = new LeagueShown()): string
    {
        return $head->ranking !== null
            ? $this->twig->render('league/ranking/embed.html.twig', [
                'head' => $head,
                'rows_html' => $this->rankingPublicRenderer->embedRowsHtml($head, $head->ranking),
                'theme' => $theme,
                'live_topics' => self::liveTopics($head),
            ])
            : self::withoutIndentation($this->twig->render('league/embed.html.twig', [
                'tables' => $this->guestTables($head, $shown),
                'shown' => $shown,
                'theme' => $theme,
                'live_topics' => self::liveTopics($head),
            ]));
    }

    /**
     * The topics an open page or embed listens to, space-separated (assets/standing_live.js reads several).
     */
    public static function liveTopics(LeaguePublicHead $head): string
    {
        return implode(' ', [
            LeagueLiveUpdates::topic($head->id),
            ...array_map(CompetitionStandingsLiveUpdates::topic(...), $head->publicMemberCompetitionIds),
        ]);
    }

    /**
     * @param null|string $viewerPlayerId only for a viewer's own answer, never for one that is shared (LeagueSnapshots)
     */
    private function render(LeaguePublicTables $tables, LeaguePublicHead $head, null|string $viewerPlayerId = null, null|string $division = null): string
    {
        return self::withoutIndentation($this->twig->render('league/_tables.html.twig', [
            'tables' => $tables,
            'with_puzzles' => true,
            'calm' => true,
            'viewer_player_id' => $viewerPlayerId,
            'own_division' => $viewerPlayerId !== null ? LeagueOwnDivision::key($tables->view, $viewerPlayerId) : null,
            'open_division' => $division,
            'part_links' => $tables->view->part !== null ? [
                'route' => 'league_detail',
                'params' => ['slug' => $head->slug],
                // What the live updates of the part fetch
                'table_url' => $this->urlGenerator->generate('league_table', ['leagueId' => $head->id, 'table' => $tables->view->part->key, 'round' => $tables->view->weekRanking?->position]),
            ] : null,
        ]));
    }

    /**
     * A big league is thousands of cells, each indented by its template - half of the table part was spaces (2026-12-19:
     * 75 players, 4 tables, 12 rounds). Only runs of white space with a line break become one line break; nothing in the
     * table part keeps its white space.
     */
    private static function withoutIndentation(string $html): string
    {
        return (string) preg_replace('/\s*\n\s*/', "\n", $html);
    }

    /**
     * @throws LeagueNotFound
     */
    private static function public(LeaguePublicHead $head): LeaguePublicHead
    {
        if ($head->isPublic() === false) {
            throw new LeagueNotFound();
        }

        return $head;
    }
}
