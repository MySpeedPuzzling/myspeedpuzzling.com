<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Estimates;

use SpeedPuzzling\Web\Controller\Native\NativeHistoricalLocationController;
use SpeedPuzzling\Web\Exceptions\CanNotChooseEstimatesPeople;
use SpeedPuzzling\Web\Exceptions\NotAMemberOfPuzzlingTeam;
use SpeedPuzzling\Web\Exceptions\PuzzlingTeamNotFound;
use SpeedPuzzling\Web\Message\ChangeEstimatesLineUp;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\EstimateCardRequest;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\Turbo\TurboBundle;

/**
 * Stores "Estimates for" (docs/features/pair-team-predictions/README.md D4) and brings the viewer back:
 * - from the apps' native sheet (`in_sheet`): /refresh_historical_location - the sheet closes, the list below reloads;
 * - from a page (Turbo): a `refresh` stream with morph and the scroll kept - the list re-renders in place;
 * - else a redirect to `return` (ReturnUrl) or the viewer's collection.
 * `team` = one of the viewer's teams, `with` = the codes ticked in "Choose people…", neither = Solo. A team the viewer is not
 * in, or somebody they may not choose, changes nothing.
 */
final class ChangeEstimatesLineUpController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'estimates_line_up';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
    ) {
    }

    #[Route(path: '/{_locale}/estimates-for', name: 'change_estimates_line_up', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        assert($profile !== null);

        $returnUrl = ReturnUrl::tryFrom($request->query->getString('return'));
        $redirect = $returnUrl !== null
            ? $this->redirect($returnUrl->path, Response::HTTP_SEE_OTHER)
            : $this->redirectToRoute('puzzle_library', ['playerId' => $profile->playerId], Response::HTTP_SEE_OTHER);

        if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token'))) {
            return $redirect;
        }

        $teamId = $request->request->getString('team');

        try {
            $this->messageBus->dispatch(new ChangeEstimatesLineUp(
                $profile->playerId,
                $teamId !== '' ? $teamId : null,
                $teamId === '' ? EstimateCardRequest::fromQuery($request->request->all()['with'] ?? null) : [],
            ));
        } catch (NotAMemberOfPuzzlingTeam | PuzzlingTeamNotFound) {
            // Unwrapped by UnwrapHttpExceptionMiddleware (they carry an HTTP status): a team that is not the viewer's
            return $redirect;
        } catch (HandlerFailedException $exception) {
            $previous = $exception->getPrevious();

            if (!$previous instanceof NotAMemberOfPuzzlingTeam && !$previous instanceof PuzzlingTeamNotFound && !$previous instanceof CanNotChooseEstimatesPeople) {
                throw $exception;
            }

            return $redirect;
        }

        if ($request->request->getBoolean('in_sheet') && PlatformDetector::fromRequest($request)->isNativeApp()) {
            return $this->redirect(NativeHistoricalLocationController::REFRESH, Response::HTTP_SEE_OTHER);
        }

        if ($request->getPreferredFormat() === TurboBundle::STREAM_FORMAT && $request->headers->has('Turbo-Frame') === false) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return new Response('<turbo-stream action="refresh" method="morph" scroll="preserve"></turbo-stream>', Response::HTTP_OK, ['Content-Type' => 'text/vnd.turbo-stream.html']);
        }

        return $redirect;
    }
}
