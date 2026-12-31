<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * "No more reminders from this event" in the e-mail about missing answers, and its `List-Unsubscribe`. Signed, so it works without
 * signing in and for nobody else's row; it never expires, as ClaimInvitationsRefusalUrl.
 */
readonly final class AnswerRemindersRefusalUrl
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private UriSigner $uriSigner,
    ) {
    }

    public function forParticipant(string $participantId, string $locale): string
    {
        return $this->uriSigner->sign($this->urlGenerator->generate(
            'answer_reminders_refuse',
            ['_locale' => $locale, 'participantId' => $participantId],
            UrlGeneratorInterface::ABSOLUTE_URL,
        ));
    }
}
