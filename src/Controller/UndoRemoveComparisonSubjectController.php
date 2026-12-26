<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Exceptions\CanNotBePutBack;
use SpeedPuzzling\Web\Message\PutComparisonSubjectsBack;
use SpeedPuzzling\Web\Services\PeopleWords;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ComparisonLimits;
use SpeedPuzzling\Web\Value\ComparisonSubjectBack;
use SpeedPuzzling\Web\Value\ReturnUrl;
use SpeedPuzzling\Web\Value\UndoOffer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\Turbo\TurboBundle;

/**
 * Undo in the message after somebody left the comparison, or after all of a line-up did (docs/features/undo.md). The compare page
 * draws its component again, with the filters as they are; any other page is opened again.
 */
final class UndoRemoveComparisonSubjectController extends AbstractController
{
    public const string CSRF_TOKEN_ID = RemoveComparisonSubjectController::CSRF_TOKEN_ID;

    public const string COMPARE_PAGE = 'compare-page';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private PeopleWords $words,
    ) {
    }

    #[Route(
        path: '/{_locale}/compare/remove/undo',
        name: 'comparison_remove_undo',
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();
        $subjects = array_map(
            static fn (mixed $field): null|ComparisonSubjectBack => is_string($field) ? ComparisonSubjectBack::tryFromField($field) : null,
            array_values(array_slice($request->request->all('subjects'), 0, ComparisonLimits::MEMBER)),
        );
        $subjects = array_values(array_filter($subjects));

        if (
            $viewer === null
            || $subjects === []
            || UndoOffer::isFor($request, $viewer->playerId) === false
            || $this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false
        ) {
            return new Response(status: Response::HTTP_CONFLICT);
        }

        try {
            $this->messageBus->dispatch(new PutComparisonSubjectsBack($viewer->playerId, $subjects));
        } catch (CanNotBePutBack) {
            return new Response(status: Response::HTTP_CONFLICT);
        }

        $message = count($subjects) > 1
            ? $this->words->allBackInComparison()
            : $this->words->backInComparison($this->words->ofSubject($subjects[0]->ref, $viewer->playerId));

        if ($request->request->getString('context') === self::COMPARE_PAGE && $request->getPreferredFormat() === TurboBundle::STREAM_FORMAT) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('comparison/_undone_stream.html.twig', ['message' => $message]);
        }

        $this->addFlash('success', $message);
        $returnUrl = ReturnUrl::tryFrom($request->request->getString('return'));

        return $returnUrl !== null ? $this->redirect($returnUrl->path) : $this->redirectToRoute('comparison');
    }
}
