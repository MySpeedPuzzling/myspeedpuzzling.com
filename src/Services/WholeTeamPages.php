<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Controller\GuestRegistrationLinkController;
use SpeedPuzzling\Web\Results\GuestRegistrationView;
use SpeedPuzzling\Web\Value\WholeTeamPage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** The two pages somebody's own pair or team stands on, for its card and its windows */
readonly final class WholeTeamPages
{
    private const string CSRF_PREFIX = 'whole-team-';

    public function __construct(
        private UrlGeneratorInterface $urls,
    ) {
    }

    /** "Your registration" */
    public function ofAccount(string $competitionId, string $playerId): WholeTeamPage
    {
        return new WholeTeamPage(
            $competitionId,
            $playerId,
            guestRegistrationId: null,
            participantId: null,
            route: 'my_whole_team',
            parameters: ['competitionId' => $competitionId],
            url: $this->urls->generate('my_registration', ['competitionId' => $competitionId]),
            csrfId: self::CSRF_PREFIX . $competitionId,
        );
    }

    /** The page of a registration without an account */
    public function ofLink(GuestRegistrationView $view, string $token): WholeTeamPage
    {
        return new WholeTeamPage(
            $view->competitionId,
            playerId: null,
            guestRegistrationId: $view->id,
            participantId: $view->participantId,
            route: 'guest_registration_link_team',
            parameters: ['token' => $token],
            url: $this->urls->generate('guest_registration_link', ['token' => $token]),
            csrfId: GuestRegistrationLinkController::CSRF_TOKEN_ID,
        );
    }
}
