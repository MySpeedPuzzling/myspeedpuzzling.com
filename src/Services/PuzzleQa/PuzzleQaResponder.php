<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleQa;

use SpeedPuzzling\Web\Query\GetPuzzleQa;
use SpeedPuzzling\Web\Query\GetPuzzleQaWriteContext;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PuzzleQaLanguage;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/**
 * The answer every Q&A POST gives (docs/features/home-feed/phase-5-puzzle-qa.md "Asking and tipping", "The question"):
 * - with the Turbo Stream Accept header: streams into the same document - the puzzle page's section and its entry-line
 *   items, the question's body (morphed, focus stays), a changed tip's row on the Q&A page, the feed card's done state, a toast; from the site modal also the
 *   modal closed. A target the page does not have is simply not there;
 * - in the apps (a native modal form): 303 to /refresh_historical_location - the modal closes, the page below refreshes;
 * - otherwise a 303 to the return URL, the question or the puzzle page's section (a full-page POST never answers 200).
 */
readonly final class PuzzleQaResponder
{
    public function __construct(
        private GetPuzzleQa $getPuzzleQa,
        private GetPuzzleQaWriteContext $context,
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private PlatformDetector $platformDetector,
        private Environment $twig,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * @param array{done_question?: string, done_name?: null|string} $card the feed card a posted answer changes in place
     * @param bool $fromForm the ask / tip / edit form: a page of its own (the apps' native modal, a page without JS) has
     *                       none of the targets - only the site modal answers with the stream
     * @param null|string $tipId the tip that was changed: the Q&A page has no section, only its row
     */
    public function changed(Request $request, string $puzzleId, null|string $questionId, null|string $toast, array $card = [], bool $fromForm = false, null|string $tipId = null): Response
    {
        $inModal = $request->headers->get('Turbo-Frame') === 'modal-frame';

        if (self::wantsStream($request) && ($fromForm === false || $inModal)) {
            $viewer = $this->retrieveLoggedUserProfile->getProfile();
            $viewerId = $viewer?->playerId;

            $response = new Response($this->twig->render('puzzle_qa/_changed.stream.html.twig', [
                'puzzle_id' => $puzzleId,
                'section' => $this->getPuzzleQa->sectionOf($puzzleId, $viewerId, PuzzleQaLanguage::ofLocale($request->getLocale())),
                'solved' => $viewerId !== null && $this->context->hasSolved($viewerId, $puzzleId),
                'question_page' => $questionId !== null && $viewerId !== null ? $this->getPuzzleQa->question($questionId, $viewerId) : null,
                'tip' => $tipId !== null && $viewerId !== null ? $this->getPuzzleQa->tip($tipId, $viewerId) : null,
                'close_modal' => $inModal,
                'toast' => $toast,
                'card' => $card,
            ]));
            $response->headers->set('Content-Type', 'text/vnd.turbo-stream.html; charset=UTF-8');

            return self::private($response);
        }

        if ($this->platformDetector->isNativeApp() && $request->request->getBoolean('native_modal')) {
            return self::private(new RedirectResponse('/refresh_historical_location', Response::HTTP_SEE_OTHER));
        }

        $back = ReturnUrl::tryFrom($request->request->getString('return'));

        if ($back !== null) {
            $url = (string) $back;
        } elseif ($questionId !== null) {
            $url = $this->urlGenerator->generate('puzzle_qa_question', ['puzzleId' => $puzzleId, 'questionId' => $questionId]) . '#answers';
        } else {
            $url = $this->urlGenerator->generate('puzzle_detail', ['puzzleId' => $puzzleId]) . '#puzzle-qa';
        }

        return self::private(new RedirectResponse($url, Response::HTTP_SEE_OTHER));
    }

    public static function wantsStream(Request $request): bool
    {
        return str_contains((string) $request->headers->get('Accept'), 'text/vnd.turbo-stream.html');
    }

    /**
     * A guest's read page (docs/features/home-feed/phase-5-puzzle-qa.md "As built: the guest view"): the same for every
     * guest, so it keeps the shared edge cache's default (AnonymousCacheHeadersSubscriber, 60 s) - no Cache-Control of
     * its own; noindex like every Q&A page (the puzzle page is the indexable place)
     */
    public static function guest(Response $response): Response
    {
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }

    public static function private(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
