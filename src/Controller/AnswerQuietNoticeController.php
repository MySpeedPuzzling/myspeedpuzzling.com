<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Message\AnswerQuietNotice;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\QuietNotice;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\EnumRequirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Tell me next time" / "No, thanks" on the line that offers a quiet notice (docs/features/quiet-notices.md): the line itself, a
 * Turbo Frame, says what happened. Without scripts the notice's topic of the settings does.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AnswerQuietNoticeController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'quiet_notice';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/dat-vedet/{notice}',
            'en' => '/en/tell-me/{notice}',
            'es' => '/es/tell-me/{notice}',
            'ja' => '/ja/tell-me/{notice}',
            'fr' => '/fr/tell-me/{notice}',
            'de' => '/de/tell-me/{notice}',
        ],
        name: 'answer_quiet_notice',
        requirements: ['notice' => new EnumRequirement(QuietNotice::class)],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, QuietNotice $notice): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('homepage');
        }

        $answer = match ($request->request->get('answer')) {
            'yes' => true,
            'no' => false,
            default => null,
        };
        $isValid = $answer !== null && $this->isCsrfTokenValid(self::CSRF_TOKEN_ID, (string) $request->request->get('_token'));

        if ($isValid) {
            $this->messageBus->dispatch(new AnswerQuietNotice($player->playerId, $notice, $answer));
        }

        if ($request->headers->get('Turbo-Frame') === "quiet-notice-{$notice->value}") {
            return $this->render('notifications/_quiet_notice_offer.html.twig', [
                'notice' => $notice->value,
                'state' => $isValid ? ($answer ? 'on' : 'off') : 'failed',
            ], new Response(status: $isValid ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
        }

        return $this->redirectToRoute('notification_settings_topic', ['topic' => $notice->kind()->topic()->value], Response::HTTP_SEE_OTHER);
    }
}
