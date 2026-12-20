<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineAdvance;

use SpeedPuzzling\Web\Entity\OnlineRound;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use SpeedPuzzling\Web\Controller\Leagues\ManageLeagueWeeksController;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What every post of the hosts' pages for "Solve in advance" shares (venue-parts.md §7): the round and its hosts, the
 * form's token, the acting player - and the words of a refusal.
 */
final readonly class AdvanceHostActions
{
    // The forms' own stateless token id (config/packages/csrf.php)
    public const string CSRF_TOKEN_ID = 'submit';

    public function __construct(
        private AdvanceHosts $advanceHosts,
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private CsrfTokenManagerInterface $csrfTokenManager,
        private RequestStack $requestStack,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @return array{OnlineRound, null|string} the acting host's player id - null: the form has expired, nothing is done
     */
    public function admit(Request $request, string $roundId): array
    {
        $onlineRound = $this->advanceHosts->onlineRound($roundId);
        $valid = $this->csrfTokenManager->isTokenValid(new CsrfToken(self::CSRF_TOKEN_ID, $request->request->getString('_token')));
        $playerId = $valid ? $this->retrieveLoggedUserProfile->getProfile()?->playerId : null;

        if ($playerId === null) {
            $this->say('warning', 'expired');
        }

        return [$onlineRound, $playerId];
    }

    public function refused(OnlineAdvanceRefused $refused): void
    {
        $this->say('warning', 'refused.' . $refused->reason);
    }

    /**
     * @param array<string, string|int> $params
     */
    public function say(string $type, string $key, array $params = [], null|string $landing = null, string $group = 'flash'): void
    {
        $session = $this->requestStack->getSession();

        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($type, $this->translator->trans('online_advance.' . $group . '.' . $key, $params));

            if ($landing !== null) {
                // Turbo loses the "#" of a redirect
                $session->getFlashBag()->add(ManageLeagueWeeksController::LANDING_FLASH, $landing);
            }
        }
    }
}
