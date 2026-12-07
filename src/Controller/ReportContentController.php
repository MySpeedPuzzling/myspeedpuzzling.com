<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Entity\ResultPhoto;
use SpeedPuzzling\Web\FormData\ContentReportFormData;
use SpeedPuzzling\Web\FormType\ContentReportFormType;
use SpeedPuzzling\Web\Message\ReportContent;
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
 * "Report" on a player's profile, a result (or one of its photos: `?photo=N`) or a marketplace listing
 * (docs/features/content-reports.md) - opened in the
 * shared modal (`modal-frame`), a full page otherwise. The reported thing is checked by the handler (404 when it is gone
 * or the reporter's own).
 */
final class ReportContentController extends AbstractController
{
    public function __construct(
        readonly private MessageBusInterface $messageBus,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/report/{type}/{subjectId}',
        name: 'report_content',
        requirements: [
            '_locale' => 'en|cs|es|ja|fr|de',
            'type' => 'player|result|listing',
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
        $data = new ContentReportFormData();
        // "Report photo" in the photo viewer (docs/features/result-photos.md §5): the photo's place, carried through the
        // form's action and a refused submit
        $photo = $subjectType === ReportedContentType::Result ? self::photoPosition($request) : null;

        if ($photo !== null) {
            $data->reason = ContentReportReason::InappropriatePhoto;
        }

        $form = $this->createForm(ContentReportFormType::class, $data, ['subject_type' => $subjectType]);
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
        ];

        if ($isModalRequest) {
            return $this->render('report_content/_modal.html.twig', $context);
        }

        return $this->render('report_content/page.html.twig', $context);
    }

    private static function photoPosition(Request $request): null|int
    {
        $photo = $request->query->getInt('photo');

        return $photo >= 1 && $photo <= ResultPhoto::MAX_PHOTOS ? $photo : null;
    }
}
