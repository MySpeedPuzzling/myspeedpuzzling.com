<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleChess;

use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\PuzzleChessFeature;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Service\Attribute\Required;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The pages of kept games of puzzle chess (docs/features/puzzle-chess.md "Our games"): only for who played. A stranger's game and no
 * game are the same 404, and with the switch off every address is one, before anybody is asked to sign in
 */
abstract class AbstractPuzzleChessGameController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'puzzle_chess_kept_game';

    protected PuzzleChessFeature $puzzleChessFeature;
    protected RetrieveLoggedUserProfile $retrieveLoggedUserProfile;
    protected MessageBusInterface $messageBus;
    protected TranslatorInterface $translator;

    #[Required]
    public function setServices(PuzzleChessFeature $puzzleChessFeature, RetrieveLoggedUserProfile $retrieveLoggedUserProfile, MessageBusInterface $messageBus, TranslatorInterface $translator): void
    {
        $this->puzzleChessFeature = $puzzleChessFeature;
        $this->retrieveLoggedUserProfile = $retrieveLoggedUserProfile;
        $this->messageBus = $messageBus;
        $this->translator = $translator;
    }

    protected function reader(): PlayerProfile
    {
        if (!$this->puzzleChessFeature->isOn()) {
            throw $this->createNotFoundException();
        }

        return $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();
    }

    /**
     * @return string the user id, for the message
     */
    protected function whoPosts(Request $request): string
    {
        $this->reader();

        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        return $this->getUser()?->getUserIdentifier() ?? throw $this->createAccessDeniedException();
    }

    /**
     * To the very address the person came from, with its "saved": the apps go back only to the same address, another query is
     * another page to them and the game would lie over itself
     */
    protected function backToTheGame(Request $request, string $gameId): Response
    {
        return $this->redirectToRoute('puzzle_chess_kept_game', ['gameId' => $gameId] + ($request->query->has('saved') ? ['saved' => 1] : []), Response::HTTP_SEE_OTHER);
    }

    protected static function unlisted(Response $response): Response
    {
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
