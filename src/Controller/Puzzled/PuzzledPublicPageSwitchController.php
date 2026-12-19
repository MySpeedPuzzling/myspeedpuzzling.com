<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Puzzled;

use SpeedPuzzling\Web\Exceptions\PrivateOwnerMustConfirmPuzzledPublicPage;
use SpeedPuzzling\Web\Message\ChangePuzzledPublicPage;
use SpeedPuzzling\Web\Query\GetYearRecap;
use SpeedPuzzling\Web\Services\Puzzled\EnsureYearRecap;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardUrls;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledStoryAvailability;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The switch of the opt-in public page on the owner's own share step (docs/features/puzzled-2026.md "The public page"):
 * always the signed-in player's own year - the request names nobody. Only for a player who has their own story
 * (PuzzledStoryAvailability: signed in and a solve of the year); anybody else
 * gets a 404, a guest too (a POST has nothing to sign in for).
 *
 * A stateless-CSRF POST (`enabled`, `privateOwnerConfirmed`). The story page has no Turbo, so its Stimulus controller
 * sends it with `Accept: application/json` and gets `{"open": bool, "url": null|string, "cards": {style: Story card
 * URL}}` (the public URL for Copy link once open; the owner's card URLs as they are now - a private owner's card shows
 * their name while the page is open and `#CODE` otherwise, so the switch changes every card version and the URLs the
 * share step holds would be 404s), 409 `{"confirm": true}` when a private owner has not confirmed the warning yet, 422 for a bad token -
 * the story keeps its place. Without JavaScript: a 303 back to the story.
 */
final class PuzzledPublicPageSwitchController extends AbstractController
{
    // Stateless (config/packages/csrf.php): the story page is opened in the apps and on the web without a session write
    public const string CSRF_TOKEN_ID = 'puzzled_public_page';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private PuzzledStoryAvailability $puzzledStoryAvailability,
        readonly private EnsureYearRecap $ensureYearRecap,
        readonly private MessageBusInterface $messageBus,
        readonly private GetYearRecap $getYearRecap,
        readonly private PuzzledCardUrls $puzzledCardUrls,
    ) {
    }

    #[Route(
        path: '/{_locale}/puzzled/2026/public-page',
        name: 'puzzled_public_switch',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['POST'],
    )]
    public function __invoke(Request $request): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        // A year without a solve has nothing to show anybody else: no public page to switch
        if ($viewer === null || $this->puzzledStoryAvailability->isStoryFor($viewer) === false || $this->puzzledStoryAvailability->hasYear($viewer) === false) {
            throw new NotFoundHttpException();
        }

        $wantsJson = str_contains((string) $request->headers->get('Accept'), 'application/json');

        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            return $wantsJson ? self::answer(['error' => 'csrf'], Response::HTTP_UNPROCESSABLE_ENTITY) : $this->back();
        }

        $enabled = $request->request->getBoolean('enabled');
        // The story computed it before its share step was shown - this only makes sure a row is there to switch
        $this->ensureYearRecap->ensure($viewer->playerId, PuzzledStoryController::YEAR);

        try {
            $this->messageBus->dispatch(new ChangePuzzledPublicPage(
                playerId: $viewer->playerId,
                year: PuzzledStoryController::YEAR,
                enabled: $enabled,
                privateOwnerConfirmed: $request->request->getBoolean('privateOwnerConfirmed'),
            ));
        } catch (HandlerFailedException $exception) {
            if (!$exception->getPrevious() instanceof PrivateOwnerMustConfirmPuzzledPublicPage) {
                throw $exception;
            }

            return $wantsJson ? self::answer(['confirm' => true], Response::HTTP_CONFLICT) : $this->back();
        }

        if ($wantsJson === false) {
            return $this->back();
        }

        $recap = $this->getYearRecap->forOwner($viewer->playerId, PuzzledStoryController::YEAR);
        $cards = $recap === null ? null : $this->puzzledCardUrls->forOwner($recap, $viewer, $request->getLocale());

        return self::answer([
            'open' => $enabled,
            'url' => $enabled ? $this->generateUrl('puzzled_public', ['code' => $viewer->code], UrlGeneratorInterface::ABSOLUTE_URL) : null,
            'cards' => $cards === null ? [] : array_map(static fn (array $urls): string => $urls['story'], $cards['styles']),
        ]);
    }

    private function back(): Response
    {
        return $this->redirectToRoute('puzzled_story', status: Response::HTTP_SEE_OTHER);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function answer(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        $response = new JsonResponse($data, $status);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
