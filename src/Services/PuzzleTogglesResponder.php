<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Value\UndoOffer;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\UX\Turbo\TurboBundle;
use Twig\Environment;

/**
 * The answer to one tap on the puzzle page's collection switch and to its Undo: the switches, the pills and the ⋯ menu as they
 * are now, and a message - or, for a form sent without Turbo, back to the page.
 */
readonly final class PuzzleTogglesResponder
{
    public function __construct(
        private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        private Environment $twig,
        private UrlGeneratorInterface $urlGenerator,
        private RequestStack $requestStack,
    ) {
    }

    /**
     * @param null|string $message null = the switch says it all
     */
    public function answer(
        Request $request,
        string $playerId,
        string $puzzleId,
        null|string $message = null,
        string $type = 'success',
        null|UndoOffer $undo = null,
        null|string $detailsUrl = null,
    ): Response {
        if ($request->getPreferredFormat() !== TurboBundle::STREAM_FORMAT) {
            $session = $this->requestStack->getSession();

            if ($message !== null && $session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add($type, $message);
            }

            return new RedirectResponse($this->urlGenerator->generate('puzzle_detail', ['puzzleId' => $puzzleId]), Response::HTTP_SEE_OTHER);
        }

        $request->setRequestFormat(TurboBundle::STREAM_FORMAT);
        // Read before the write, maybe - what is drawn now asks again
        $this->getUserPuzzleStatuses->reset();

        return new Response($this->twig->render('puzzle/_at_once_stream.html.twig', [
            'puzzle_id' => $puzzleId,
            'puzzle_statuses' => $this->getUserPuzzleStatuses->byPlayerId($playerId),
            'message' => $message,
            'message_type' => $type,
            'undo' => $undo,
            'details_url' => $detailsUrl,
        ]), headers: ['Content-Type' => TurboBundle::STREAM_MEDIA_TYPE]);
    }
}
