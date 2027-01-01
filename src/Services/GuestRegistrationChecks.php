<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersMissing;
use SpeedPuzzling\Web\Exceptions\RegistrationNotOpen;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Services\Email\EmailDomainMailCheck;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueAttempts;
use SpeedPuzzling\Web\Services\Turnstile\TurnstileVerifier;
use SpeedPuzzling\Web\Value\GuestName;
use SpeedPuzzling\Web\Value\GuestRegistrationForm;
use SpeedPuzzling\Web\Value\MistypedEmailDomain;
use SpeedPuzzling\Web\Value\ParticipantEmail;
use SpeedPuzzling\Web\Value\RoundRegistrationRefusal;
use SpeedPuzzling\Web\Value\TurnstileVerdict;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * What stands between the open form of a registration without an account and the e-mail it sends
 * (docs/features/competitions-management/registration.md "Bots and floods"). In this order: what was typed, the bot check, the
 * limits - a person's bot check is never used up on a mistake, and a refused robot uses up nobody's limit. The answers
 * are the same for every address, registered here or not - the limit of mails to one address is silent for that reason
 * (RequestGuestRegistrationHandler).
 */
readonly final class GuestRegistrationChecks
{
    public const string TURNSTILE_ACTION = 'guest_registration';

    public function __construct(
        private TurnstileVerifier $turnstile,
        private EmailDomainMailCheck $emailDomainMailCheck,
        private RateLimiterFactoryInterface $guestRegistrationIpLimiter,
        private RateLimiterFactoryInterface $guestRegistrationEventLimiter,
        private CompetitionRepository $competitionRepository,
        private RoundRegistrations $roundRegistrations,
        private ClockInterface $clock,
        private RegistrationOwnQuestions $ownQuestions,
        private WholeTeams $wholeTeams,
    ) {
    }

    /**
     * Everything the person has to correct, at once
     *
     * @return array<string, string> field (`name`, `email`, `phone`, `rounds`, `division`, `privacy`, `own-<question>`) => translation key
     */
    public function mistakes(string $competitionId, GuestRegistrationForm $form): array
    {
        $mistakes = GuestName::read($form->name) === null ? ['name' => 'guest_registration.refusal.name_invalid'] : [];
        $address = ParticipantEmail::read($form->email);

        if (is_string($address) === false) {
            $mistakes['email'] = 'guest_registration.refusal.email_invalid';
        } elseif (MistypedEmailDomain::isMistyped($address)) {
            $mistakes['email'] = 'newsletter.flash.mistyped_email';
        } elseif ($this->emailDomainMailCheck->acceptsNoMail($address)) {
            $mistakes['email'] = 'newsletter.flash.domain_no_mail';
        }

        $competition = $this->competitionRepository->get($competitionId);
        $own = $this->ownQuestions->read($competition, $this->ownQuestions->askedOf($competition, $form->roundIds), $form->ownAnswers);

        return $mistakes
            + $this->mistakesInRounds($competition, $form)
            + RegistrationAnswersMissing::messagesOf($competition->registrationQuestions()->missingIn($form->answers()), $own->refusals, $this->wholeTeams->readAll($competition, $form->roundIds, $form->teams, null)->refusals);
    }

    /**
     * @param bool $botCheck false = asked again for what passed it before
     *
     * @return null|string translation key of why no mail may be sent now, null = it may
     */
    public function refusal(Request $request, string $competitionId, bool $botCheck = true): null|string
    {
        if ($botCheck && $this->turnstile->isOn()) {
            $verdict = $this->turnstile->verify(
                $request->request->getString('cf-turnstile-response'),
                self::TURNSTILE_ACTION,
                $request->getHost(),
                $request->getClientIp(),
            );

            if ($verdict !== TurnstileVerdict::Passed) {
                return $verdict === TurnstileVerdict::Unavailable ? 'online_join.error.check_unavailable' : 'online_join.error.check_failed';
            }
        }

        $limiters = [
            $this->guestRegistrationIpLimiter->create(OnlineVenueAttempts::addressOf($request->getClientIp())),
            $this->guestRegistrationEventLimiter->create(strtolower($competitionId)),
        ];

        foreach ($limiters as $limiter) {
            if ($limiter->consume()->isAccepted() === false) {
                return 'guest_registration.form.too_many';
            }
        }

        return null;
    }

    /**
     * What the handler would refuse, said beside the other mistakes - it decides again when the request is written
     *
     * @return array<string, string>
     */
    private function mistakesInRounds(Competition $competition, GuestRegistrationForm $form): array
    {
        if ($competition->takesRegistrationsByRound() === false) {
            return [];
        }

        try {
            $this->roundRegistrations->plan($competition, null, $form->roundIds, [], $form->divisionId, $this->clock->now());
        } catch (RoundRegistrationRefused $refused) {
            return [self::fieldOf($refused->refusal) => 'round_registration.refusal.' . $refused->refusal->value];
        } catch (RegistrationNotOpen) {
            // Nothing to correct in the form
        }

        return [];
    }

    public static function fieldOf(RoundRegistrationRefusal $refusal): string
    {
        return $refusal === RoundRegistrationRefusal::DivisionMissing || $refusal === RoundRegistrationRefusal::DivisionUnknown ? 'division' : 'rounds';
    }
}
