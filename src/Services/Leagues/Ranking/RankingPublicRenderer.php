<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

use SpeedPuzzling\Web\Results\League\LeaguePublicHead;
use SpeedPuzzling\Web\Results\League\Ranking\RankingHead;
use SpeedPuzzling\Web\Results\League\Ranking\RankingPersonView;
use SpeedPuzzling\Web\Results\League\Ranking\RankingView;
use SpeedPuzzling\Web\Services\Leagues\LeagueSnapshots;
use Twig\Environment;

/**
 * The public surfaces of a ranking over time, for LeaguePublicRenderer (which decides by the head's kind): the table part
 * of the page - a guest's once per LeagueSnapshots key, a signed-in viewer's for them alone (their blocklist, allow list and
 * own place) -, the rows of the embed and the guests' JSON.
 */
readonly final class RankingPublicRenderer
{
    /**
     * A page of a big ranking starts with the first ones and offers the rest
     */
    public const int SHOWN = 200;
    private const int SHOWN_IN_EMBED = 50;

    public function __construct(
        private RankingReader $reader,
        private RankingRulesInWords $rulesInWords,
        private LeagueSnapshots $leagueSnapshots,
        private Environment $twig,
    ) {
    }

    public function tableHtml(LeaguePublicHead $head, RankingHead $ranking, string $locale, null|string $viewerPlayerId, bool $all): string
    {
        if ($viewerPlayerId === null) {
            return $this->leagueSnapshots->guestHtml($head, $locale, fn (): string => $this->table($head, $ranking, $this->reader->view($head->id, $ranking, null, asGuest: true), $all), $all ? 'all' : '');
        }

        return $this->table($head, $ranking, $this->reader->view($head->id, $ranking, $viewerPlayerId), $all);
    }

    /**
     * The organisers' preview: what they would publish, never through the guests' cache.
     */
    public function previewHtml(LeaguePublicHead $head, RankingHead $ranking, string $viewerPlayerId, bool $all): string
    {
        return $this->table($head, $ranking, $this->reader->view($head->id, $ranking, $viewerPlayerId), $all);
    }

    public function embedRowsHtml(LeaguePublicHead $head, RankingHead $ranking): string
    {
        return $this->twig->render('league/ranking/_table.html.twig', [
            'head' => $head,
            'view' => $this->reader->view($head->id, $ranking, null, asGuest: true),
            'limit' => self::SHOWN_IN_EMBED,
            'embed' => true,
        ]);
    }

    /**
     * The guests' JSON, without the per-request URL and time: additive only, as a season's.
     *
     * @return array<string, mixed>
     */
    public function json(LeaguePublicHead $head, RankingHead $ranking): array
    {
        $view = $this->reader->view($head->id, $ranking, null, asGuest: true);
        $person = static fn (RankingPersonView $person): array => [
            'name' => $person->name,
            'country' => $person->country,
            'place' => $person->row->place,
            'points' => $person->row->total % 100 === 0 ? intdiv($person->row->total, 100) : $person->row->total / 100,
            'events' => $person->row->played,
            'eventsCounted' => $person->row->counted,
            'eventsToGo' => $person->row->toGo,
        ];

        return [
            'league' => ['id' => $head->id, 'name' => $head->name, 'kind' => 'ranking', 'home' => $head->home->name],
            'rules' => $ranking->rules->toArray(),
            'changedAt' => $ranking->changedAt?->format(\DateTimeInterface::ATOM),
            'ranked' => array_map($person, $view->ranked),
            'notRankedYet' => array_map($person, $view->notRanked),
        ];
    }

    private function table(LeaguePublicHead $head, RankingHead $ranking, RankingView $view, bool $all): string
    {
        return $this->twig->render('league/ranking/_table.html.twig', [
            'head' => $head,
            'view' => $view,
            'limit' => $all ? null : self::SHOWN,
            'embed' => false,
            'short' => $this->rulesInWords->short($ranking->rules),
            'how' => $this->rulesInWords->of($ranking->rules, $view->brought, $view->results),
            'changed_at' => $ranking->changedAt,
        ]);
    }
}
