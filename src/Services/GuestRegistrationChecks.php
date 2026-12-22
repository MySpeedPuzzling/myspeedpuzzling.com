<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Services\Email\EmailDomainMailCheck;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueAttempts;
use SpeedPuzzling\Web\Services\Turnstile\TurnstileVerifier;
use SpeedPuzzling\Web\Value\GuestName;
use SpeedPuzzling\Web\Value\MistypedEmailDomain;
use SpeedPuzzling\Web\Value\ParticipantEmail;
use SpeedPuzzling\Web\Value\TurnstileVerdict;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * What stands between the open form of a registration without an account and the e-mail it sends
 * (docs/features/competitions-management/registration.md "Bots and floods"). In this order: the fields, the bot check, the
 * limits - a person's bot check is never used up on a mistake, and a refused robot uses up nobody's limit. The answers
 * are the same for every address, registered here or not.
 */
readonly final class GuestRegistrationChecks
{
    public const string TURNSTILE_ACTION = 'guest_registration';

    public function __construct(
        private TurnstileVerifier $turnstile,
        private EmailDomainMailCheck $emailDomainMailCheck,
        private RateLimiterFactoryInterface $guestRegistrationEmailLimiter,
        private RateLimiterFactoryInterface $guestRegistrationIpLimiter,
        private RateLimiterFactoryInterface $guestRegistrationEventLimiter,
    ) {
    }

    /**
     * @return array<string, string> field (`name`, `email`, `form`) => translation key; empty = the mail may be sent
     */
    public function problems(Request $request, string $competitionId, string $name, string $email): array
    {
        $address = ParticipantEmail::read($email);
        $problems = GuestName::read($name) === null ? ['name' => 'guest_registration.refusal.name_invalid'] : [];

        if (is_string($address) === false) {
            return $problems + ['email' => 'guest_registration.refusal.email_invalid'];
        }

        if (MistypedEmailDomain::isMistyped($address)) {
            $problems['email'] = 'newsletter.flash.mistyped_email';
        } elseif ($this->emailDomainMailCheck->acceptsNoMail($address)) {
            $problems['email'] = 'newsletter.flash.domain_no_mail';
        }

        if ($problems !== []) {
            return $problems;
        }

        if ($this->turnstile->isOn()) {
            $verdict = $this->turnstile->verify(
                $request->request->getString('cf-turnstile-response'),
                self::TURNSTILE_ACTION,
                $request->getHost(),
                $request->getClientIp(),
            );

            if ($verdict !== TurnstileVerdict::Passed) {
                return ['form' => $verdict === TurnstileVerdict::Unavailable ? 'online_join.error.check_unavailable' : 'online_join.error.check_failed'];
            }
        }

        foreach (
            [
            $this->guestRegistrationIpLimiter->create(OnlineVenueAttempts::addressOf($request->getClientIp())),
            $this->guestRegistrationEventLimiter->create(strtolower($competitionId)),
            $this->guestRegistrationEmailLimiter->create($address),
            ] as $limiter
        ) {
            if ($limiter->consume()->isAccepted() === false) {
                return ['form' => 'guest_registration.form.too_many'];
            }
        }

        return [];
    }
}
