<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Entity\ResultPhoto;
use SpeedPuzzling\Web\Exceptions\ReportedContentNotFound;
use SpeedPuzzling\Web\FormData\ContentReportFormData;
use SpeedPuzzling\Web\FormType\ContentReportFormType;
use SpeedPuzzling\Web\Message\ReportContent;
use SpeedPuzzling\Web\Query\GetEventPhotos;
use SpeedPuzzling\Web\Query\GetGallery;
use SpeedPuzzling\Web\Query\GetReactableResult;
use SpeedPuzzling\Web\Query\GetPuzzleQa;
use SpeedPuzzling\Web\Query\GetResultComments;
use SpeedPuzzling\Web\Services\EventCollection\ReportableEventPuzzle;
use SpeedPuzzling\Web\Services\Gallery\GalleryAccess;
use SpeedPuzzling\Web\Services\Gallery\GalleryReportProof;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ContentReportReason;
use SpeedPuzzling\Web\Value\ReportedContentType;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * "Report" on a player's profile, a result (or one of its photos: `?photo=N`), a marketplace listing, a gallery
 * (`?proof=`, docs/features/galleries.md §4.3) or an event photo (E3) (docs/features/content-reports.md) - opened in the
 * shared modal (`modal-frame`), a full page otherwise. The reported thing is checked by the handler (404 when it is gone
 * or the reporter's own). A gallery is checked before anything renders, too: the form of a gallery the reporter may
 * not see (a link without the proof of its current token, somebody else's chosen album…) is the 404 an unknown id gets.
 */
final class ReportContentController extends AbstractController
{
    public function __construct(
        readonly private MessageBusInterface $messageBus,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private TranslatorInterface $translator,
        readonly private GetGallery $getGallery,
        readonly private GalleryReportProof $galleryReportProof,
        readonly private GetEventPhotos $getEventPhotos,
        readonly private GetResultComments $getResultComments,
        readonly private GetPuzzleQa $getPuzzleQa,
        readonly private GetReactableResult $getReactableResult,
        readonly private ReportableEventPuzzle $reportableEventPuzzle,
    ) {
    }

    #[Route(
        path: '/{_locale}/report/{type}/{subjectId}',
        name: 'report_content',
        requirements: [
            '_locale' => 'en|cs|es|ja|fr|de',
            'type' => 'player|result|listing|gallery|event_photo|result_comment|puzzle_qa_entry|event_puzzle',
            'subjectId' => '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}',
        ],
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $type, string $subjectId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            throw $this->createAccessDeniedException();
        }

        $subjectType = ReportedContentType::from($type);
        $galleryProof = null;

        if ($subjectType === ReportedContentType::Gallery) {
            $galleryProof = $this->checkGallery($subjectId, $player->playerId, $request->query->getString('proof'));
        }

        if ($subjectType === ReportedContentType::EventPhoto) {
            $this->checkEventPhoto($subjectId, $player->playerId);
        }

        if ($subjectType === ReportedContentType::ResultComment) {
            $this->checkResultComment($subjectId, $player->playerId);
        }

        // A question, answer or tip (docs/features/home-feed/phase-5-puzzle-qa.md): one the reporter is shown, never their own
        if ($subjectType === ReportedContentType::PuzzleQaEntry && $this->getPuzzleQa->isReportableBy($subjectId, $player->playerId) === false) {
            throw new ReportedContentNotFound();
        }

        // A puzzle somebody brings to an event (docs/features/collections/event-collections.md): one the reporter is shown
        if ($subjectType === ReportedContentType::EventPuzzle && $this->reportableEventPuzzle->isReportableBy($subjectId, $player->playerId) === false) {
            throw new ReportedContentNotFound();
        }

        $data = new ContentReportFormData();
        // "Report photo" in the photo viewer (docs/features/result-photos.md §5): the photo's place, carried through the
        // form's action and a refused submit
        $photo = $subjectType === ReportedContentType::Result ? self::photoPosition($request) : null;

        if ($photo !== null) {
            $data->reason = ContentReportReason::InappropriatePhoto;
        }

        $form = $this->createForm(ContentReportFormType::class, $data, [
            'subject_type' => $subjectType,
        ]);
        $form->handleRequest($request);

        $isModalRequest = $request->headers->get('Turbo-Frame') === 'modal-frame';
        $returnUrl = ReturnUrl::tryFrom($request->query->getString('return'));

        if ($form->isSubmitted() && $form->isValid()) {
            assert($data->reason !== null);

            $this->messageBus->dispatch(new ReportContent(
                reporterId: $player->playerId,
                subjectType: $subjectType,
                subjectId: $subjectId,
                reason: $data->reason,
                details: $data->details,
                photoPosition: $photo,
                galleryProof: $galleryProof,
            ));

            if ($isModalRequest) {
                $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

                return $this->render('report_content/_success_stream.html.twig');
            }

            $this->addFlash('success', $this->translator->trans('content_report.sent'));

            return $this->redirect($returnUrl !== null ? (string) $returnUrl : $this->generateUrl('homepage'));
        }

        $context = [
            'report_form' => $form,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'return_url' => $returnUrl,
            'photo' => $photo,
            'proof' => $galleryProof,
        ];

        if ($isModalRequest) {
            return $this->render('report_content/_modal.html.twig', $context);
        }

        return $this->render('report_content/page.html.twig', $context);
    }

    /**
     * @return string the proof, carried through the form's action
     * @throws ReportedContentNotFound
     */
    private function checkGallery(string $galleryId, string $reporterId, string $proof): string
    {
        $gallery = $this->getGallery->byIdFor($galleryId, $reporterId);
        $proofValid = $gallery !== null && $proof !== '' && $this->galleryReportProof->isValid($proof, $gallery->galleryId, $gallery->shareToken);

        if ($gallery === null || GalleryAccess::mayReport($gallery, $proofValid) === false) {
            throw new ReportedContentNotFound();
        }

        return $proof;
    }

    /**
     * An event photo the reporter does not see on the event's Photos page: the 404 an unknown id
     * gets, before anything renders - the handler asks the same (GetEventPhotos::seenBy())
     *
     * @throws ReportedContentNotFound
     */
    private function checkEventPhoto(string $photoId, string $reporterId): void
    {
        if ($this->getEventPhotos->seenBy($photoId, $reporterId) === null) {
            throw new ReportedContentNotFound();
        }
    }

    /**
     * A comment the reporter is not shown (the thread's rules - a shadowed comment is shown to its author only), on a
     * result they cannot open, or their own: the 404 an unknown id gets, before anything renders - the handler asks the
     * same (docs/features/home-feed/phase-4-comments.md "Edit, delete, report, block")
     *
     * @throws ReportedContentNotFound
     */
    private function checkResultComment(string $commentId, string $reporterId): void
    {
        $comment = $this->getResultComments->shownTo($commentId, $reporterId);

        if (
            $comment === null
            || strtolower($comment['author_id']) === strtolower($reporterId)
            || $this->getReactableResult->forViewer([$comment['time_id']], $reporterId) === []
        ) {
            throw new ReportedContentNotFound();
        }
    }

    private static function photoPosition(Request $request): null|int
    {
        $photo = $request->query->getInt('photo');

        return $photo >= 1 && $photo <= ResultPhoto::MAX_PHOTOS ? $photo : null;
    }
}
