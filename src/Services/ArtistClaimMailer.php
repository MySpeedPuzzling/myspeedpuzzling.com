<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\ArtistClaim;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The player's e-mail about the admin's decision on their claim / request of an artist page
 * (docs/features/artists/README.md "P6"), in the player's language - like organization_approved / _rejected.
 * Nothing is sent to a player without an account e-mail.
 */
readonly final class ArtistClaimMailer
{
    public function __construct(
        private MailerInterface $mailer,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urlGenerator,
        private PlayerAccountEmail $playerAccountEmail,
    ) {
    }

    public function approved(ArtistClaim $claim, Artist $artist): void
    {
        $locale = $claim->player->locale ?? 'en';

        $this->send($claim, 'artist_claim_approved', $locale, [
            'artistName' => $artist->name,
            'note' => $claim->decisionNote,
            'editUrl' => $this->urlGenerator->generate('edit_artist_page', [
                'artistId' => $artist->id->toString(),
                '_locale' => $locale,
            ], UrlGeneratorInterface::ABSOLUTE_URL),
        ]);
    }

    public function rejected(ArtistClaim $claim): void
    {
        $locale = $claim->player->locale ?? 'en';

        $this->send($claim, 'artist_claim_rejected', $locale, [
            'artistName' => $claim->artist->name ?? $claim->proposedName ?? '',
            'note' => $claim->decisionNote,
            'forArtistsUrl' => $this->urlGenerator->generate('for_artists', ['_locale' => $locale], UrlGeneratorInterface::ABSOLUTE_URL),
        ]);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function send(ArtistClaim $claim, string $template, string $locale, array $context): void
    {
        $to = $this->playerAccountEmail->ofPlayer($claim->player);

        if ($to === null) {
            return;
        }

        $email = (new TemplatedEmail())
            ->to($to)
            ->locale($locale)
            ->subject($this->translator->trans($template . '.subject', domain: 'emails', locale: $locale))
            ->htmlTemplate('emails/' . $template . '.html.twig')
            ->context($context);
        $email->getHeaders()->addTextHeader('X-Transport', 'transactional');

        $this->mailer->send($email);
    }
}
