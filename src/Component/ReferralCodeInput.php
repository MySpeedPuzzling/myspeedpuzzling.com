<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ForgetReferral;
use SpeedPuzzling\Web\Message\RememberReferral;
use SpeedPuzzling\Web\Query\GetPendingReferral;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\ReferralSource;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\TwigComponent\Attribute\PostMount;

/**
 * "Know someone who sent you here?": the code goes to the player's account at once (docs/features/referral-program.md
 * "Remembered on the account"), so it counts wherever they become a member
 */
#[AsLiveComponent]
final class ReferralCodeInput
{
    use DefaultActionTrait;

    #[LiveProp(writable: true)]
    public string $code = '';

    #[LiveProp]
    public null|string $validatedAffiliateName = null;

    #[LiveProp]
    public null|string $error = null;

    public function __construct(
        private readonly PlayerRepository $playerRepository,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly GetPendingReferral $getPendingReferral,
        private readonly MessageBusInterface $messageBus,
        private readonly ClockInterface $clock,
    ) {
    }

    #[PostMount]
    public function prefill(): void
    {
        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        $affiliate = $playerId !== null ? $this->getPendingReferral->ofPlayer($playerId) : null;

        if ($affiliate === null) {
            return;
        }

        $this->code = $affiliate->code;
        $this->validatedAffiliateName = PlayerDisplayName::of($affiliate->name, $affiliate->code);
    }

    #[LiveAction]
    public function validateCode(): void
    {
        $code = ltrim(trim($this->code), '#');
        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        $this->validatedAffiliateName = null;
        $this->error = null;

        if ($code === '' || $playerId === null) {
            return;
        }

        try {
            $affiliate = $this->playerRepository->getByCode($code);
        } catch (PlayerNotFound) {
            $affiliate = null;
        }

        // The player's own code credits nobody
        if ($affiliate === null || !$affiliate->isInReferralProgram() || $affiliate->id->toString() === $playerId) {
            $this->error = 'referral.code_not_found';

            return;
        }

        $this->messageBus->dispatch(new RememberReferral($playerId, $affiliate->code, ReferralSource::Code, $this->clock->now()));
        $this->validatedAffiliateName = PlayerDisplayName::of($affiliate->name, $affiliate->code);
    }

    #[LiveAction]
    public function clearCode(): void
    {
        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

        if ($playerId !== null) {
            $this->messageBus->dispatch(new ForgetReferral($playerId));
        }

        $this->code = '';
        $this->validatedAffiliateName = null;
        $this->error = null;
    }
}
