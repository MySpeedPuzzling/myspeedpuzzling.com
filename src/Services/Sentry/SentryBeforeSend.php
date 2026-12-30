<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Sentry;

use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;

/**
 * What every event and transaction goes through before it is sent (`before_send`, `before_send_transaction` -
 * config/packages/sentry.php, config/services.php): no personal link's token of an online competition, no e-mailed
 * account deletion or password reset link's token (OnlineTokenSentryScrubber), nothing a player typed into their own fields (OwnFieldsSentryScrubber), nothing of the
 * apps' social sign-in hand-off - token, verifier, confirmation cookie, nonce (NativeAuthSentryScrubber), no phone's push
 * token (PushTokenSentryScrubber), no `Authorization` header - the widget's token, a personal access or OAuth2 token
 * (AuthorizationHeaderSentryScrubber), nothing typed into the online venue's forms - the passcode, a guest's name
 * (OnlineVenueSentryScrubber) - or into the forms that register somebody to an event (RegistrationSentryScrubber),
 * no value of a row the database refused - the error's text, the statement's parameters, the form (RefusedRowText through
 * OnlineTokenSentryScrubber, RefusedRowSentryScrubber). Breadcrumbs (`before_breadcrumb`) lose the online tokens, the push tokens and an
 * `Authorization` header. Events
 * from the apps are tagged with the app's platform and version (NativeAppSentryTagger); the apps' JavaScript errors are
 * grouped by message + file and lose the beacon's raw body (NativeJsErrorSentryGrouping).
 * Last, an error event's id is kept on the request for the error page's code (SentryErrorCode).
 */
final readonly class SentryBeforeSend
{
    public function __construct(
        private OnlineTokenSentryScrubber $onlineTokenScrubber,
        private OwnFieldsSentryScrubber $ownFieldsScrubber,
        private NativeAuthSentryScrubber $nativeAuthScrubber,
        private NativeAppSentryTagger $nativeAppTagger,
        private PushTokenSentryScrubber $pushTokenScrubber,
        private NativeJsErrorSentryGrouping $nativeJsErrorGrouping,
        private AuthorizationHeaderSentryScrubber $authorizationScrubber,
        private OnlineVenueSentryScrubber $onlineVenueScrubber,
        private RegistrationSentryScrubber $registrationScrubber,
        private RefusedRowSentryScrubber $refusedRowScrubber,
        private SentryErrorCode $errorCode,
    ) {
    }

    /**
     * @return \Closure(Event, null|EventHint): Event
     */
    public function beforeSend(): \Closure
    {
        return fn (Event $event, null|EventHint $hint = null): Event => $this->errorCode->remember($this->nativeJsErrorGrouping->apply($this->nativeAppTagger->tag($this->pushTokenScrubber->scrub(
            $this->nativeAuthScrubber->scrub($this->ownFieldsScrubber->scrub($this->onlineTokenScrubber->scrub($this->authorizationScrubber->scrub($this->onlineVenueScrubber->scrub($this->registrationScrubber->scrub($this->refusedRowScrubber->scrub($event))))))),
        ))));
    }

    /**
     * @return \Closure(Breadcrumb): Breadcrumb
     */
    public function beforeBreadcrumb(): \Closure
    {
        $online = $this->onlineTokenScrubber->beforeBreadcrumb();

        return static fn (Breadcrumb $breadcrumb): Breadcrumb => AuthorizationHeaderSentryScrubber::scrubBreadcrumb(PushTokenSentryScrubber::scrubBreadcrumb($online($breadcrumb)));
    }
}
