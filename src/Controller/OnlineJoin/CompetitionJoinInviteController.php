<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineJoin;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\ParticipantLinkRequest;
use SpeedPuzzling\Web\Exceptions\CompetitionJoinInviteNotAvailable;
use SpeedPuzzling\Web\Exceptions\CompetitionJoinInviteNotFound;
use SpeedPuzzling\Web\Message\AnswerCompetitionJoinInvite;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Query\GetRefusedParticipantLinks;
use SpeedPuzzling\Web\Repository\CompetitionJoinInviteRepository;
use SpeedPuzzling\Web\Repository\OnlineCheckInRequestRepository;
use SpeedPuzzling\Web\Repository\ParticipantLinkRequestRepository;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueLiveUpdates;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\JoinInviteAnswer;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "X added you to their team" - the picked co-puzzler's answer to a pick on the join link (docs/features/online-
 * competitions/join-link.md D5): GET shows who asks, the event, the round and the pair/team; POST `answer` = accept
 * (AnswerCompetitionJoinInvite: linked to the member row - their results will be theirs) or decline (the name stays as
 * a guest). The URL names the member's participant; only the invited player (signed in) finds an invite there -
 * anybody else gets the neutral "not available" page, as does an answered invite, a removed member or a block either
 * way between the two (never says "block"). The asker is named even when private (sending was their consent, like the
 * partner finder's request), never shown by their picture. A yes after somebody else was let in under the name links
 * nobody: the page says the organiser sorts it out (`somebody_came`), and afterwards that they did not
 * confirm it (`not_confirmed`). Private, never cached or indexed.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CompetitionJoinInviteController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'submit';

    public function __construct(
        private readonly CompetitionJoinInviteRepository $inviteRepository,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly GetUserBlocks $getUserBlocks,
        private readonly MessageBusInterface $messageBus,
        private readonly ParticipantLinkRequestRepository $linkRequestRepository,
        private readonly OnlineCheckInRequestRepository $checkInRequestRepository,
        private readonly GetRefusedParticipantLinks $getRefusedParticipantLinks,
        private readonly OnlineVenueLiveUpdates $venueLiveUpdates,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/pozvanka-do-tymu/{participantId}',
            'en' => '/en/team-invite/{participantId}',
            'es' => '/es/team-invite/{participantId}',
            'ja' => '/ja/team-invite/{participantId}',
            'fr' => '/fr/team-invite/{participantId}',
            'de' => '/de/team-invite/{participantId}',
        ],
        name: 'competition_join_invite',
        requirements: ['participantId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $participantId): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            throw $this->createAccessDeniedException();
        }

        $invite = $this->inviteRepository->findForPlayer($participantId, $profile->playerId);
        $inviter = $invite?->invitedByPlayer;

        if (
            $invite === null
            || $inviter === null
            || $invite->participantRound->participant->isDeleted()
            || $this->getUserBlocks->blockedEitherWay($profile->playerId, [$inviter->id->toString()]) !== []
        ) {
            return $this->page('not_available', null, Response::HTTP_NOT_FOUND);
        }

        $pageUrl = $this->generateUrl('competition_join_invite', ['participantId' => $participantId]);

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
                return $this->private($this->redirect($pageUrl, Response::HTTP_SEE_OTHER));
            }

            $accept = $request->request->getString('answer') === 'accept';

            $competitionId = $invite->participantRound->round->competition->id->toString();
            $waited = $this->waitsForOrganiser($invite->participantRound->participant, $profile->playerId);

            try {
                $linked = $this->messageBus->dispatch(new AnswerCompetitionJoinInvite(
                    competitionId: $competitionId,
                    inviteId: $invite->id->toString(),
                    playerId: $profile->playerId,
                    accept: $accept,
                ))->last(HandledStamp::class)?->getResult();
            } catch (CompetitionJoinInviteNotFound) {
                // Unwrapped by UnwrapHttpExceptionMiddleware (a 404 exception)
                return $this->page('not_available', null, Response::HTTP_NOT_FOUND);
            } catch (HandlerFailedException $failed) {
                $previous = $failed->getPrevious();

                if ($previous instanceof CompetitionJoinInviteNotAvailable) {
                    return $this->page($previous->alreadyInRound ? 'already_in' : 'not_available', null, Response::HTTP_UNPROCESSABLE_ENTITY);
                }

                throw $failed;
            }

            // Somebody else came to the place: the hosts see it at the name - and no more once a no took such a yes back
            if ($linked === false || ($accept === false && $waited)) {
                $this->venueLiveUpdates->attendanceChanged($competitionId);
            }

            return $this->private($this->redirect($pageUrl, Response::HTTP_SEE_OTHER));
        }

        $member = $invite->participantRound->participant;
        $linkedByOrganiser = $member->player?->id->toString() === $profile->playerId;
        $state = match (true) {
            $invite->isAnswered() === false && $linkedByOrganiser => 'accepted',
            $invite->isAnswered() === false && $this->waitsForOrganiser($member, $profile->playerId) => 'somebody_came',
            $invite->isAnswered() === false && $this->isNotConfirmed($member, $profile->playerId) => 'not_confirmed',
            $invite->isAnswered() === false => 'open',
            $invite->answer === JoinInviteAnswer::Accepted => 'accepted',
            default => 'declined',
        };

        return $this->page($state, [
            'invite' => $invite,
            'inviter_name' => PlayerDisplayName::of($inviter->name, $inviter->code),
            'page_url' => $pageUrl,
            'csrf_token_id' => self::CSRF_TOKEN_ID,
            'compete_url' => $state === 'accepted' && $invite->participantRound->participant->isGoing() && $invite->participantRound->participant->onlineToken !== null
                ? $this->generateUrl('compete_link', ['token' => $invite->participantRound->participant->onlineToken])
                : null,
        ], Response::HTTP_OK);
    }

    /**
     * Their yes came after somebody else was let in under this name (AnswerCompetitionJoinInviteHandler)
     */
    private function waitsForOrganiser(CompetitionParticipant $member, string $playerId): bool
    {
        return array_any(
            $this->linkRequestRepository->pendingOfParticipant($member),
            static fn (ParticipantLinkRequest $request): bool => $request->player->id->toString() === $playerId,
        );
    }

    /**
     * ... and the organiser said no to it: another yes is refused for as long as the other person is in
     */
    private function isNotConfirmed(CompetitionParticipant $member, string $playerId): bool
    {
        return $member->player === null
            && $this->checkInRequestRepository->hasSomebodyElseIn($member->id->toString(), $playerId)
            && $this->getRefusedParticipantLinks->forClaim($member->competition->id->toString(), $member->id->toString(), $playerId)['refusedPair'];
    }

    /**
     * @param null|array<string, mixed> $context
     */
    private function page(string $state, null|array $context, int $status): Response
    {
        return $this->private($this->render('online_join/invite.html.twig', ['state' => $state] + ($context ?? []), new Response(status: $status)));
    }

    private function private(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex');
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }
}
