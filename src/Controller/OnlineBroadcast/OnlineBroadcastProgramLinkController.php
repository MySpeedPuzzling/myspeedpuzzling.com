<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineBroadcast;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\OnlineStageRefused;
use SpeedPuzzling\Web\Message\RegenerateProgramToken;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Services\Broadcast\ProgramKeys;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\Stage\StageHostApi;
use SpeedPuzzling\Web\Value\BroadcastLinkToken;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Make a new program link" on the Broadcast's director page (venue-parts.md §3 "As built: B"): a new link for OBS - 32
 * random bytes, only its hash stored (RegenerateProgramToken, refused while "Broadcast" is off: 409 `broadcast_off`).
 * The link is in this answer only (`private, no-store`) - shown once with Copy, never again, never in the state. The old
 * link stops at once: its pages get 404 and its participant leaves every hall of the event (ProgramKeys::removeOf()).
 * `lang` = the words of the picture (the director's language).
 */
final class OnlineBroadcastProgramLinkController extends AbstractController
{
    public function __construct(
        private readonly StageHostApi $api,
        private readonly OnlineStageSettingsRepository $settingsRepository,
        private readonly ProgramKeys $programKeys,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/vysilani/odkaz-pro-obs',
            'en' => '/en/online-competitions/{competitionId}/broadcast/program-link',
            'es' => '/es/online-competitions/{competitionId}/broadcast/program-link',
            'ja' => '/ja/online-competitions/{competitionId}/broadcast/program-link',
            'fr' => '/fr/online-competitions/{competitionId}/broadcast/program-link',
            'de' => '/de/online-competitions/{competitionId}/broadcast/program-link',
        ],
        name: 'online_broadcast_program_link',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId): JsonResponse
    {
        $playerId = $this->api->authorise($request, $competitionId, write: true);

        if ($playerId instanceof JsonResponse) {
            return $playerId;
        }

        $competitionId = strtolower($competitionId);
        $oldHash = $this->settingsRepository->ofCompetition($competitionId)?->programTokenHash;
        $link = BroadcastLinkToken::generate();

        try {
            $this->messageBus->dispatch(new RegenerateProgramToken($competitionId, $playerId, $link->hash));
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            if ($previous instanceof OnlineStageRefused) {
                return self::noStore(OfficialResultsApi::json([
                    'error' => $previous->refusal->value,
                    'message' => $this->translator->trans($previous->refusal->translationKey()),
                ], JsonResponse::HTTP_CONFLICT));
            }

            throw $failed;
        }

        if ($oldHash !== null) {
            $this->programKeys->removeOf($competitionId, $oldHash);
        }

        $body = OfficialResultsApi::bodyOrEmpty($request);
        $lang = is_string($body['lang'] ?? null) && in_array($body['lang'], OnlineProgramController::LOCALES, true) ? $body['lang'] : $request->getLocale();

        return self::noStore(OfficialResultsApi::json([
            'programUrl' => $this->generateUrl('online_program', ['token' => $link->token, 'lang' => $lang], UrlGeneratorInterface::ABSOLUTE_URL),
        ]));
    }

    private static function noStore(JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
