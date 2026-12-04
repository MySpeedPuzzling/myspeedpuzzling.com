<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Digital Asset Links of the Android app (docs/features/mobile-apps/links-and-quick-actions.md): Android verifies its
 * App Links intent filter (`autoVerify`) against it, and Chrome's Auth Tab verifies the https redirect of the social
 * sign-in against it (social-sign-in.md, "Verified https callback"). `get_login_creds`: passwords saved for the site are
 * offered in the app's sign-in and back (autofill / Google Password Manager; the app points here with its
 * `asset_statements` resource).
 *
 * The SHA-256 fingerprints of the certificates that sign the installed app come from ANDROID_APP_CERT_SHA256
 * (comma-separated): the upload key's (sideloaded and CI builds) AND the Play App Signing key's - every app installed
 * from Google Play is signed with the latter, which exists only after the first upload (Play Console → Test and
 * release → App integrity → App signing). Not secrets (anybody can read them from the app). No valid fingerprint
 * configured = 404, never a file that verifies nothing.
 */
final class AndroidAssetLinksController extends AbstractController
{
    public const string PACKAGE_NAME = 'com.myspeedpuzzling.app';

    private const int MAX_AGE = 3600;

    public function __construct(
        private readonly string $androidAppCertSha256,
    ) {
    }

    #[Route(
        path: '/.well-known/assetlinks.json',
        name: 'android_asset_links',
        methods: ['GET', 'HEAD'],
    )]
    public function __invoke(): JsonResponse
    {
        $fingerprints = self::fingerprints($this->androidAppCertSha256);

        if ($fingerprints === []) {
            throw new NotFoundHttpException();
        }

        $response = new JsonResponse([
            [
                'relation' => ['delegate_permission/common.handle_all_urls', 'delegate_permission/common.get_login_creds'],
                'target' => [
                    'namespace' => 'android_app',
                    'package_name' => self::PACKAGE_NAME,
                    'sha256_cert_fingerprints' => $fingerprints,
                ],
            ],
        ]);

        return AppleAppSiteAssociationController::publicJson($response, self::MAX_AGE);
    }

    /**
     * "AB:CD:…" (32 bytes, colon-separated, any case, whitespace around) - anything else is dropped.
     *
     * @return list<string>
     */
    public static function fingerprints(string $configured): array
    {
        $fingerprints = [];

        foreach (explode(',', $configured) as $value) {
            $value = strtoupper(trim($value));

            if (preg_match('/^[0-9A-F]{2}(?::[0-9A-F]{2}){31}$/', $value) === 1) {
                $fingerprints[] = $value;
            }
        }

        return array_values(array_unique($fingerprints));
    }
}
