<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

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
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('puzzle_card', $this->attributes(...), ['is_safe' => ['html']]),
        ];
    }

    /**
     * @param null|PuzzleCardLines $lines of the VIEWER's times (UserPuzzleStatuses::$puzzleCardLines, PuzzleCardLines::byPuzzle()), never of
     *     the list's owner; null without one
     * @param bool $nobodySolved nobody at all has solved it, the viewer neither
     * @param bool $hasEstimate the list shows the viewer an estimate for it
     */
    public function attributes(
        string $puzzleId,
        string $name,
        int $pieces,
        null|string $brand,
        null|PuzzleCardLines $lines = null,
        bool $nobodySolved = false,
        bool $hasEstimate = false,
    ): string {
        $request = $this->requestStack->getMainRequest();

        if ($request === null) {
            return '';
        }

        $route = $request->attributes->get('_canonical_route') ?? $request->attributes->get('_route');

        if (is_string($route) && $this->onlineEventPages->includes($route)) {
            return '';
        }

        // The words of the card itself, whose spaces are entities
        $facts = html_entity_decode($this->translator->trans('pieces_count', ['%count%' => $pieces]), ENT_QUOTES | ENT_HTML5);
        $attributes = [
            'data-opens-puzzle-card' => $this->urlGenerator->generate('puzzle_card', ['puzzleId' => $puzzleId]),
            'data-card-name' => $name,
            'data-card-facts' => $brand === null ? $facts : $facts . ' · ' . $brand,
        ];
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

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
}
