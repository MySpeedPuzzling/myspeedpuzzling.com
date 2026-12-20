<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineStage;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\OnlineStageRefused;
use SpeedPuzzling\Web\Message\AddOnlineSlides;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\Stage\OnlineSlideFiles;
use SpeedPuzzling\Web\Services\Stage\StageHostApi;
use SpeedPuzzling\Web\Value\StageRefusal;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A slide added (venue-parts.md §3 "Showing something to everybody"): one picture per post (multipart `file` + `slideId`,
 * a version 7 id the page made - a resend adds nothing twice), the site's picture rules and a pixel cap checked first
 * (OnlineSlideFiles::refusalOf(), never decoding it), then AddOnlineSlides - converted and stored outside any
 * transaction and lock, the row under the stage's lock. Hosts only, the CSRF header like every stage write.
 * `{ok: true}`, or 422 `{error, message}` (unreadable, too many).
 */
final class OnlineStageSlidesController extends AbstractController
{
    public function __construct(
        private readonly StageHostApi $api,
        private readonly OnlineSlideFiles $slideFiles,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/scena/snimky',
            'en' => '/en/online-competitions/{competitionId}/stage/slides',
            'es' => '/es/online-competitions/{competitionId}/stage/slides',
            'ja' => '/ja/online-competitions/{competitionId}/stage/slides',
            'fr' => '/fr/online-competitions/{competitionId}/stage/slides',
            'de' => '/de/online-competitions/{competitionId}/stage/slides',
        ],
        name: 'online_stage_slides',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId): JsonResponse
    {
        $playerId = $this->api->authorise($request, $competitionId, write: true, json: false);

        if ($playerId instanceof JsonResponse) {
            return $playerId;
        }

        $file = $request->files->get('file');
        $slideId = $request->request->getString('slideId');

        if (!$file instanceof UploadedFile || Uuid::isValid($slideId) === false) {
            return $this->refused(StageRefusal::SlideUnreadable);
        }

        $refusal = $this->slideFiles->refusalOf($file);

        if ($refusal !== null) {
            return $this->refused($refusal);
        }

        try {
            $this->messageBus->dispatch(new AddOnlineSlides(strtolower($competitionId), $playerId, [$file], [strtolower($slideId)]));
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            if ($previous instanceof OnlineStageRefused) {
                return $this->refused($previous->refusal);
            }

            throw $failed;
        } catch (OnlineStageRefused $refused) {
            return $this->refused($refused->refusal);
        }

        return OfficialResultsApi::json(['ok' => true]);
    }

    private function refused(StageRefusal $refusal): JsonResponse
    {
        return OfficialResultsApi::json([
            'error' => $refusal->value,
            'message' => $this->translator->trans($refusal->translationKey(), ['%limit%' => intdiv(OnlineSlideFiles::MAX_PIXELS, 1_000_000)]),
        ], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
    }
}
