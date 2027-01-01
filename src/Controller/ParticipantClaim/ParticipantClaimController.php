<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ParticipantClaim;

use SpeedPuzzling\Web\Query\GetParticipantClaimPage;
use SpeedPuzzling\Web\Query\GetRoundsUnderAnotherName;
use SpeedPuzzling\Web\Query\GetTeamPlacesToTake;
use SpeedPuzzling\Web\Results\ParticipantClaimPage;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\CompetitionDetailUrl;
use SpeedPuzzling\Web\Services\ParticipantLinking\ClaimPageLimit;
use SpeedPuzzling\Web\Services\ParticipantLinking\ClaimTokenMemo;
use SpeedPuzzling\Web\Services\ParticipantLinking\RoundsGoingAlong;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A personal claim link's page (docs/features/competitions-management/participant-linking.md §6.5): the organiser
 * handed this link to one person - "Jan Mikeš - is this you?". A GET never writes (mail scanners and prefetchers open
 * links); "Yes, link my profile" posts to participant_claim_confirm. One state per visit:
 * - `not_valid` (404): an unknown or cleared token, a removed participant, or an event not publicly visible to anybody
 *   off its team - one text for all, nothing named (DraftCanaryTest);
 * - `draft_team`: the event's team on its draft's link - it works once the event is published;
 * - `no_profile`: signed in to an account without a player profile - nothing to link (a failed registration);
 * - `guest`: sign in or create an account and come back here (a validated `?return=`) - nothing says whether an account
 *   exists;
 * - `unlinked`, `already_yours`, `belongs_to_other` (the dispute is offered), `other_participant` (the switch).
 *
 * Limits (ClaimPageLimit): per player when signed in, per IP for guests, counted before anything is read; a token the database
 * does not know is remembered for a few seconds (ClaimTokenMemo) - asked again it costs no statement. `private, no-store`,
 * `Referrer-Policy: same-origin` (the token never leaves the site in a Referer), `X-Robots-Tag: noindex, nofollow`;
 * the route name keeps the token out of the logs (OnlineTokenRedactor).
 */
final class ParticipantClaimController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'submit';
    /** In the address: "I'm not playing" was chosen, the page asks once - opening it changes nothing */
    public const string NOT_PLAYING = 'not_playing';

    public function __construct(
        private readonly GetParticipantClaimPage $getParticipantClaimPage,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly CompetitionDetailUrl $competitionDetailUrl,
        private readonly ClaimTokenMemo $claimTokenMemo,
        private readonly ClaimPageLimit $claimPageLimit,
        private readonly GetRoundsUnderAnotherName $getRoundsUnderAnotherName,
        private readonly RoundsGoingAlong $roundsGoingAlong,
        private readonly GetTeamPlacesToTake $getTeamPlacesToTake,
    ) {
    }

    #[Route(
        path: '/{_locale}/claim/{token}',
        name: 'participant_claim',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $token): Response
    {
        $viewerPlayerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

        if ($this->claimPageLimit->accepts($request, $viewerPlayerId) === false) {
            return self::withPrivateHeaders($this->render('participant_claim/page.html.twig', ['state' => 'too_many', 'page' => null], new Response(status: Response::HTTP_TOO_MANY_REQUESTS)));
        }

        if ($this->claimTokenMemo->isUnknown($token)) {
            return $this->notValid();
        }

        $page = $this->getParticipantClaimPage->byToken($token, $viewerPlayerId);

        if ($page === null) {
            $this->claimTokenMemo->rememberUnknown($token);

            return $this->notValid();
        }

        // Not remembered: the organiser may put the person back on the list
        if ($page->removed) {
            return $this->notValid();
        }

        if ($page->publiclyVisible === false) {
            if ($this->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $page->competitionId) === false) {
                return $this->notValid();
            }

            return $this->page('draft_team', $page, $token);
        }

        return $this->page(self::state($page, $viewerPlayerId, signedIn: $this->getUser() !== null), $page, $token, $request->query->getBoolean(self::NOT_PLAYING));
    }

    /**
     * What the page says to this viewer about this participant (§6.5's table)
     */
    public static function state(ParticipantClaimPage $page, null|string $viewerPlayerId, bool $signedIn = false): string
    {
        return match (true) {
            // Signed in, but the account has no player profile (its creation failed) - signing in again would not help
            $viewerPlayerId === null && $signedIn => 'no_profile',
            $viewerPlayerId === null => 'guest',
            $page->isLinkedTo($viewerPlayerId) => 'already_yours',
            $page->linkedPlayerId !== null => 'belongs_to_other',
            $page->viewerOtherName !== null => 'other_participant',
            default => 'unlinked',
        };
    }

    /**
     * The token is in the address: never stored by a browser or a proxy, never passed on in a Referer, never indexed
     */
    public static function withPrivateHeaders(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        // This Cache-Control stands - the session listener must not stamp its own over it for signed-in visitors
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }

    private function page(string $state, ParticipantClaimPage $page, string $token, bool $isNotPlaying = false): Response
    {
        $viewerPlayerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

        // Written down for a pair or team: said as such, with a way to say no
        $teamPlaces = $page->linkedPlayerId === null && $state !== 'draft_team' ? $this->getTeamPlacesToTake->ofParticipant($page->competitionId, $page->participantId) : [];

        return self::withPrivateHeaders($this->render('participant_claim/page.html.twig', [
            'state' => $state,
            'page' => $page,
            'team_places' => $teamPlaces,
            'asks_not_playing' => $isNotPlaying && $teamPlaces !== [],
            // Not what pays for a place that goes along
            'leaves_a_payment' => $page->viewerOtherPaid && $viewerPlayerId !== null
                && $this->roundsGoingAlong->leavesAPaymentBehind($page->competitionId, $viewerPlayerId, $page->participantId, $this->getRoundsUnderAnotherName->ofPlayer($page->competitionId, $viewerPlayerId)),
            'token' => $token,
            'event_url' => $this->competitionDetailUrl->of($page->competitionId),
            // Back here after signing in or creating the account (validated by the sign-in pages - ReturnUrl)
            'return_path' => $this->generateUrl('participant_claim', ['token' => $token]),
            'csrf_token_id' => self::CSRF_TOKEN_ID,
        ]));
    }

    private function notValid(): Response
    {
        return self::withPrivateHeaders($this->render('participant_claim/page.html.twig', ['state' => 'not_valid', 'page' => null], new Response(status: Response::HTTP_NOT_FOUND)));
    }
}
