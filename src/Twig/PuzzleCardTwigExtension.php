<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Query\GetTimesOnListedPuzzles;
use SpeedPuzzling\Web\Results\TimesOnListedPuzzle;
use SpeedPuzzling\Web\Services\OnlineEventPages;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PuzzleCardLines;
use SpeedPuzzling\Web\Value\PuzzleCardShape;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `<a href="…puzzle…"{{ puzzle_card(puzzleId, name, pieces, brand) }}>` - what makes a tap on a puzzle open its card
 * (docs/features/puzzle-card.md "The tap"). The only place that writes `data-opens-puzzle-card`; players_card_controller.js on
 * <body> does the rest, on a page that includes puzzle/_card_waiting_template.html.twig. With it goes what stands on the card
 * until it is there: the name, the facts and the place of the viewer's box (PuzzleCardShape).
 *
 * Nothing is printed on the pages of online events, which stay as they are until March 2027, nor in an e-mail.
 */
final class PuzzleCardTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private UrlGeneratorInterface $urlGenerator,
        readonly private RequestStack $requestStack,
        readonly private OnlineEventPages $onlineEventPages,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private TranslatorInterface $translator,
        readonly private GetTimesOnListedPuzzles $getTimesOnListedPuzzles,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('puzzle_card', $this->attributes(...), ['is_safe' => ['html']]),
            new TwigFunction('puzzle_card_lines', $this->linesOfViewer(...)),
        ];
    }

    /**
     * @param null|PuzzleCardLines $lines of the VIEWER's times (UserPuzzleStatuses::$puzzleCardLines, PuzzleCardLines::byPuzzle(),
     *     puzzle_card_lines()), never of the list's owner; null without one
     * @param bool $nobodySolved nobody at all has solved it, the viewer neither
     * @param bool $hasEstimate the list shows the viewer an estimate for it
     * @param bool $forEverybody drawn once for several people, so nothing of the one it is drawn for may stand in it: a line of a chat,
     *     sent to the other person live. The place of the viewer's box is not said then
     */
    public function attributes(
        string $puzzleId,
        string $name,
        int $pieces,
        null|string $brand,
        null|PuzzleCardLines $lines = null,
        bool $nobodySolved = false,
        bool $hasEstimate = false,
        bool $forEverybody = false,
    ): string {
        // What is drawn for everybody is on no known page, and may be drawn by a worker
        if ($forEverybody === false && $this->isOnAPageWithCards() === false) {
            return '';
        }

        // The words of the card itself, whose spaces are entities
        $facts = html_entity_decode($this->translator->trans('pieces_count', ['%count%' => $pieces]), ENT_QUOTES | ENT_HTML5);
        $attributes = [
            'data-opens-puzzle-card' => $this->urlGenerator->generate('puzzle_card', ['puzzleId' => $puzzleId]),
            'data-card-name' => $name,
            'data-card-facts' => $brand === null ? $facts : $facts . ' · ' . $brand,
        ];
        $viewer = $forEverybody ? null : $this->retrieveLoggedUserProfile->getProfile();

        // A guest has no box
        if ($viewer !== null) {
            $attributes['data-card-box'] = PuzzleCardShape::expected($lines, $viewer->activeMembership, $viewer->timePredictionsOptedOut, $nobodySolved, $hasEstimate)->value;
        }

        $printed = '';

        foreach ($attributes as $attribute => $value) {
            $printed .= ' ' . $attribute . '="' . htmlspecialchars($value, ENT_QUOTES) . '"';
        }

        return $printed;
    }

    private function isOnAPageWithCards(): bool
    {
        $request = $this->requestStack->getMainRequest();
        $route = $request?->attributes->get('_canonical_route') ?? $request?->attributes->get('_route');

        return $request !== null && (is_string($route) === false || $this->onlineEventPages->includes($route) === false);
    }

    /**
     * `{% set card_lines = puzzle_card_lines(rows|map(row => row.puzzleId)) %}` once for a whole list, then
     * `lines: card_lines[row.puzzleId] ?? null` for each of its puzzles. Every call is a statement, for a guest and an empty list
     * none: where the page has the viewer's times already, or its own statement can say them (PuzzleCardLines::sqlListed()), take those.
     *
     * @param iterable<null|string> $puzzleIds
     *
     * @return array<string, PuzzleCardLines> by puzzle id, of the puzzles the VIEWER has a time on
     */
    public function linesOfViewer(iterable $puzzleIds): array
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null) {
            return [];
        }

        $asked = [];

        foreach ($puzzleIds as $puzzleId) {
            if ($puzzleId !== null) {
                $asked[$puzzleId] = true;
            }
        }

        return array_map(
            static fn (TimesOnListedPuzzle $times): PuzzleCardLines => $times->cardLines,
            $this->getTimesOnListedPuzzles->ofPlayer($viewer->playerId, array_map(strval(...), array_keys($asked))),
        );
    }
}
