<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use SpeedPuzzling\Web\Message\RemovePuzzleQaEntryByModerators;
use SpeedPuzzling\Web\Query\GetPuzzleQa;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaResponder;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Remove" a question, answer or tip by an admin (docs/features/home-feed/phase-5-puzzle-qa.md D-moderators): from the
 * entry's ⋯ and from the report queue (`?report=`).
 */
final class AdminRemovePuzzleQaEntryController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPuzzleQa $getPuzzleQa,
        readonly private PuzzleQaResponder $responder,
        readonly private MessageBusInterface $messageBus,
    ) {
    }

    #[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
    #[Route(
        path: '/admin/puzzle-qa/{entryId}/remove',
        name: 'admin_remove_puzzle_qa_entry',
        requirements: ['entryId' => Requirement::UID_RFC4122],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $entryId): Response
    {
        $admin = $this->retrieveLoggedUserProfile->getProfile();
        $location = $this->getPuzzleQa->locate($entryId);

        if ($admin === null || $location === null) {
            throw $this->createNotFoundException();
        }

        $reportId = $request->request->getString('report');

        if ($this->isCsrfTokenValid('puzzle_qa', $request->request->getString('_token'))) {
            $this->messageBus->dispatch(new RemovePuzzleQaEntryByModerators(strtolower($entryId), $admin->playerId, $reportId !== '' ? $reportId : null));
        }

        $back = ReturnUrl::tryFrom($request->request->getString('return'));

        if ($back !== null && PuzzleQaResponder::wantsStream($request) === false) {
            return new RedirectResponse((string) $back, Response::HTTP_SEE_OTHER);
        }

        return $this->responder->changed($request, $location['puzzle_id'], $location['question_id'] ?? ($location['kind'] === 'question' ? strtolower($entryId) : null), 'puzzle_qa.toast.removed');
    }
}
