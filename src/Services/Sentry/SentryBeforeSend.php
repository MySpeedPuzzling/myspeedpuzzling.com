<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Sentry;

use Sentry\Event;
use Sentry\EventHint;

/**
 * What every event and transaction goes through before it is sent (`before_send`, `before_send_transaction` -
 * config/packages/sentry.php, config/services.php): no personal link's token of an online competition
 * (OnlineTokenSentryScrubber), nothing a player typed into their own fields (OwnFieldsSentryScrubber), nothing of the
 * apps' social sign-in hand-off - token, verifier, confirmation cookie, nonce (NativeAuthSentryScrubber). Events from the
 * apps are tagged with the app's platform and version (NativeAppSentryTagger).
 */
final readonly class SentryBeforeSend
{
    public function __construct(
        private OnlineTokenSentryScrubber $onlineTokenScrubber,
        private OwnFieldsSentryScrubber $ownFieldsScrubber,
        private NativeAuthSentryScrubber $nativeAuthScrubber,
        private NativeAppSentryTagger $nativeAppTagger,
    ) {
    }

    /**
     * @return \Closure(Event, null|EventHint): Event
     */
    public function beforeSend(): \Closure
    {
        return fn (Event $event, null|EventHint $hint = null): Event => $this->nativeAppTagger->tag($this->nativeAuthScrubber->scrub(
            $this->ownFieldsScrubber->scrub($this->onlineTokenScrubber->scrub($event)),
        ));
    }
}
