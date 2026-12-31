<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What an iPhone says about one of its lock screen cards' tokens, the same from the page and from the app itself
 * (docs/features/mobile-apps/lock-screen.md, the bridge event `token`)
 */
final readonly class LiveCardTokenCall
{
    private function __construct(
        public string $installationId,
        public PushEnvironment $environment,
        // null = the token that starts cards on this phone
        public null|string $cardId,
        #[\SensitiveParameter]
        public string $token,
    ) {
    }

    /**
     * @return null|self null when something in it is not what an app sends
     */
    public static function fromJson(string $json): null|self
    {
        $data = json_decode($json, true);

        if (!is_array($data)) {
            return null;
        }

        $installationId = $data['installationId'] ?? null;
        $environment = is_string($data['environment'] ?? null) ? PushEnvironment::tryFrom($data['environment']) : null;
        $cardId = $data['cardId'] ?? null;
        $token = $data['token'] ?? null;

        if (
            !is_string($installationId) || preg_match(PushInstallationCookie::PATTERN, $installationId) !== 1
            || $environment === null
            || ($cardId !== null && (!is_string($cardId) || preg_match('/^[a-z]+-[0-9a-z-]{1,50}$/D', $cardId) !== 1))
            // In hex, longer than a phone's push token; Apple names no length
            || !is_string($token) || preg_match('/^[0-9a-f]{64,1024}$/D', $token) !== 1
        ) {
            return null;
        }

        return new self($installationId, $environment, $cardId, $token);
    }
}
