<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use SpeedPuzzling\Web\Services\PlatformDetector;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * TEMPORARY diagnostic (purchase test 2026-12-03, remove after): the store paywall reports what the shell's store
 * answered about the intro offer (per plan: has an intro offer, its type and period) and the server's trial
 * eligibility, so a missing trial line can be traced to the store, the shell or the page. No ids, no tokens, no prices.
 * Apps only, size-capped, rate-limited per IP like the visit-error beacon.
 */
final class NativePaywallReportController extends AbstractController
{
    private const int MAX_PAYLOAD_BYTES = 2048;

    public function __construct(
        readonly private LoggerInterface $logger,
        readonly private RateLimiterFactoryInterface $nativeVisitErrorIpLimiter,
    ) {
    }

    #[Route(
        path: '/native/paywall-report',
        name: 'native_paywall_report',
        defaults: [UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['POST'],
    )]
    public function __invoke(Request $request): Response
    {
        $userAgent = (string) $request->headers->get('User-Agent', '');
        $platform = PlatformDetector::fromUserAgent($userAgent);

        if ($platform->isNativeApp() === false) {
            throw $this->createNotFoundException();
        }

        if ($this->nativeVisitErrorIpLimiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted() === false) {
            return new Response(status: Response::HTTP_NO_CONTENT);
        }

        $payload = json_decode(substr($request->getContent(), 0, self::MAX_PAYLOAD_BYTES), associative: true);

        if (is_array($payload)) {
            $plans = [];

            foreach (is_array($payload['plans'] ?? null) ? $payload['plans'] : [] as $plan) {
                if (!is_array($plan)) {
                    continue;
                }

                $plans[] = [
                    'plan' => is_string($plan['plan'] ?? null) ? substr($plan['plan'], 0, 20) : null,
                    'period' => is_string($plan['period'] ?? null) ? substr($plan['period'], 0, 10) : null,
                    'intro' => ($plan['intro'] ?? null) === true,
                    'intro_type' => is_string($plan['introType'] ?? null) ? substr($plan['introType'], 0, 20) : null,
                    'intro_period' => is_string($plan['introPeriod'] ?? null) ? substr($plan['introPeriod'], 0, 10) : null,
                    'intro_eligible' => is_bool($plan['introEligible'] ?? null) ? $plan['introEligible'] : null,
                    'trial_line' => ($plan['trialLine'] ?? null) === true,
                ];
            }

            $this->logger->warning('Paywall trial diagnostic (temporary)', [
                'platform' => $platform->value,
                'app_version' => PlatformDetector::appVersion($userAgent),
                'trial_eligible' => ($payload['trialEligible'] ?? null) === true,
                'plans' => $plans,
            ]);
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
