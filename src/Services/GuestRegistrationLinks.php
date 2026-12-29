<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SensitiveParameter;
use SpeedPuzzling\Web\Entity\GuestRegistration;
use SpeedPuzzling\Web\Value\OnlineToken;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The personal link of a registration without an account (docs/features/competitions-management/registration.md "Without an
 * account"). Every e-mail about the registration carries it, weeks after the first one too, so its token is made from the
 * row's id and the site's secret instead of being kept: the database holds only its hash - who reads a copy of it opens
 * nobody's registration.
 */
readonly final class GuestRegistrationLinks
{
    /** The rounds to tick in the link's address, with a dot between them */
    public const string TICKED = 'ticked';

    public function __construct(
        #[Autowire(param: 'kernel.secret')]
        #[SensitiveParameter]
        private string $secret,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * For an e-mail that is about to be sent. After a change of the site's secret the links sent before still open; from the
     * next e-mail on, its link does instead.
     *
     * @param list<string> $roundIds opens "Add or change rounds" with these ticked - only ticked, the person still saves
     */
    public function of(GuestRegistration $registration, string $locale, array $roundIds = []): string
    {
        $token = $this->tokenOf($registration);
        $registration->openWith(self::hash($token));

        return $this->urlGenerator->generate('guest_registration_link', [
            'token' => $token,
            '_locale' => $locale,
            ...($roundIds === [] ? [] : [self::TICKED => implode('.', $roundIds), '_fragment' => 'change-rounds']),
        ], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    public static function hash(#[SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    private function tokenOf(GuestRegistration $registration): string
    {
        return OnlineToken::fromBytes(substr(hash_hmac('sha256', 'guest-registration|' . $registration->id->toString(), $this->secret, binary: true), 0, 16));
    }
}
