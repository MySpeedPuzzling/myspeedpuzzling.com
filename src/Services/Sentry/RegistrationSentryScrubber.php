<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Sentry;

use Sentry\Event;

/**
 * Nothing typed into the forms that register somebody to an event - with an account or without one - or into the
 * participants sheet goes to Sentry
 * (docs/features/competitions-management/registration.md "Who gets my data?"). RegistrationSentryScrubberTest generates
 * each of the routes in each language. The messages and entities are kept out by GenericObjectSerializer, the personal
 * link's token by OnlineTokenSentryScrubber.
 */
final readonly class RegistrationSentryScrubber
{
    private const string REGISTRATION_PATH = '~^/(?:[a-z]{2}/)?(?:'
        . 'registrace-bez-uctu|register-without-account'
        . '|registrace|registration'
        . '|prihlasit-se-na-udalost|join-event|unirse-evento|イベント参加|rejoindre-evenement|event-beitreten'
        . '|vyber-kol|choose-rounds'
        . '|moje-registrace|my-registration'
        // The organisers' sheet: what they type into its cells, people's phone numbers too
        . '|participants-sheet-api'
        // The name of somebody who asks to be forgotten (docs/features/internal-api.md "A person's name")
        . '|internal-api/person-names'
        . ')/~iu';

    public function scrub(Event $event): Event
    {
        $path = WithheldForm::pathOf($event);

        return $path !== null && preg_match(self::REGISTRATION_PATH, $path) === 1 ? WithheldForm::withhold($event) : $event;
    }
}
