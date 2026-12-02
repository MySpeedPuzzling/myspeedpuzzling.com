<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Push;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * APNs token-auth key and the FCM service account (docs/features/mobile-apps/push-notifications.md "Secrets"). Empty =
 * that platform does not push here. Never logged, never printed.
 */
final readonly class PushCredentials
{
    public string $apnsKeyId;
    public string $apnsTeamId;
    public string $apnsTopic;
    public string $apnsPrivateKey;

    /** @var null|array{project_id: string, client_email: string, private_key: string, token_uri: string} */
    public null|array $fcmServiceAccount;

    public function __construct(
        #[Autowire(env: 'APNS_KEY_ID')]
        string $apnsKeyId,
        #[Autowire(env: 'APNS_TEAM_ID')]
        string $apnsTeamId,
        #[Autowire(env: 'APNS_TOPIC')]
        string $apnsTopic,
        #[Autowire(env: 'APNS_PRIVATE_KEY')]
        #[\SensitiveParameter]
        string $apnsPrivateKey,
        #[Autowire(env: 'FCM_SERVICE_ACCOUNT_JSON')]
        #[\SensitiveParameter]
        string $fcmServiceAccountJson,
    ) {
        $this->apnsKeyId = trim($apnsKeyId);
        $this->apnsTeamId = trim($apnsTeamId);
        $this->apnsTopic = trim($apnsTopic);
        // A key pasted into one line of an env file keeps its line breaks as "\n"
        $this->apnsPrivateKey = trim(str_replace('\n', "\n", $apnsPrivateKey));
        $this->fcmServiceAccount = self::serviceAccount($fcmServiceAccountJson);
    }

    public function hasApns(): bool
    {
        return $this->apnsKeyId !== '' && $this->apnsTeamId !== '' && $this->apnsTopic !== ''
            && str_contains($this->apnsPrivateKey, 'PRIVATE KEY');
    }

    public function hasFcm(): bool
    {
        return $this->fcmServiceAccount !== null;
    }

    /**
     * @return null|array{project_id: string, client_email: string, private_key: string, token_uri: string}
     */
    private static function serviceAccount(string $json): null|array
    {
        if (trim($json) === '') {
            return null;
        }

        $data = json_decode($json, true);

        if (
            !is_array($data)
            || !is_string($data['project_id'] ?? null)
            || !is_string($data['client_email'] ?? null)
            || !is_string($data['private_key'] ?? null)
        ) {
            return null;
        }

        $tokenUri = $data['token_uri'] ?? null;

        return [
            'project_id' => $data['project_id'],
            'client_email' => $data['client_email'],
            'private_key' => $data['private_key'],
            'token_uri' => is_string($tokenUri) && str_starts_with($tokenUri, 'https://') ? $tokenUri : 'https://oauth2.googleapis.com/token',
        ];
    }
}
