<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * A GET never changes state: Hotwire Native iOS 1.3.1 (#274) re-requests a link whose answer is a fast redirect up to
 * three times, so a "start stopwatch" GET link started three stopwatches (docs/features/mobile-apps/STATUS.md). Actions
 * are POSTs - a form, a `data-turbo-method="post"` link or a fetch - answered with one redirect.
 *
 * Route-level guard (a heuristic, not a proof): every route answering GET whose controller dispatches a message must
 * either check the method / handle a form (it then dispatches only for a submitted POST) or be listed below with the
 * reason a repeated GET is harmless.
 */
final class StateChangingGetRoutesTest extends KernelTestCase
{
    /**
     * Route => why dispatching on GET is fine (idempotent, or the GET is a link from outside the site).
     */
    private const array REVIEWED_GET_SIDE_EFFECTS = [
        'notifications' => 'marks the notifications read on view - idempotent, never on a prefetch (PrefetchRequest)',
        'notifications_followed_times' => 'marks the followed puzzlers\' times read on view - idempotent, never on a prefetch (PrefetchRequest)',
        'notifications_dropdown' => 'marks the notifications read when the bell opens (a frame) - idempotent, never on a prefetch (PrefetchRequest)',
        'conversation_detail' => 'marks the messages read on view - idempotent, never on a prefetch (PrefetchRequest)',
        'hub' => 'retires the finished getting-started card on its last render - idempotent',
        'review_results' => 'records which e-mail contact brought the visitor (?from=) - a counter, harmless if repeated',
        'analytics_studio_round_predictions' => 'starts warming a predictions snapshot (JSON for a page script) - idempotent',
        'xp_launch_reveal' => 'claims the one-time announcement impression - idempotent',
        'membership_plan_switched' => 'Stripe portal return, syncs the subscription - idempotent, web only (D5 guard)',
        'stripe_checkout_success' => 'Stripe Checkout return - idempotent, web only (D5 guard)',
        'gift_voucher_purchased' => 'Stripe Checkout return of a gift voucher purchase - creates its vouchers once (unique session id), web only (D5 guard)',
        'membership' => 'the in-app paywall fills the player\'s store account token the first time it renders it (EnsureStoreAccountToken) - a value derived from the player id, idempotent',
        'social_link_finish' => 'OAuth callback from the provider - single-use state',
        'verify_email' => 'e-mailed verification link - idempotent',
        'api_v0_wjpf_pairing' => 'API endpoint for a partner server, never a page link',
        // Not converted yet: a guest's "Add to favorites" signs in and comes back to this GET to finish the add
        'add_player_to_favorite' => 'idempotent - a replay ends in the same state (at worst an "already in favorites" notice)',
        'remove_player_from_favorite' => 'idempotent - a replay ends in the same state (at worst a "not in favorites" notice)',
    ];

    public function testNoRouteChangesStateOnGet(): void
    {
        $router = self::getContainer()->get(RouterInterface::class);
        $unreviewed = [];
        $seen = [];

        foreach ($router->getRouteCollection()->all() as $name => $route) {
            $methods = $route->getMethods();

            if ($methods !== [] && !in_array('GET', $methods, true)) {
                continue;
            }

            $controller = $route->getDefault('_controller');

            if (!is_string($controller)) {
                continue;
            }

            $class = explode('::', $controller)[0];

            if (!class_exists($class)) {
                continue;
            }

            $canonical = $route->getDefault('_canonical_route');
            $canonical = is_string($canonical) ? $canonical : $name;
            $seen[$canonical] = true;

            $file = (new \ReflectionClass($class))->getFileName();
            $source = $file === false ? '' : (string) file_get_contents($file);

            if (preg_match('/->dispatch\(/', $source) !== 1) {
                continue;
            }

            if (preg_match('/isSubmitted|isMethod|getMethod|handleRequest/', $source) === 1) {
                continue;
            }

            if (!isset(self::REVIEWED_GET_SIDE_EFFECTS[$canonical])) {
                $unreviewed[] = $canonical . ' (' . $class . ')';
            }
        }

        self::assertSame([], array_values(array_unique($unreviewed)), 'These routes dispatch a message on GET: make the action a POST, or check the method, or list the route with why a repeated GET is harmless');

        foreach (array_keys(self::REVIEWED_GET_SIDE_EFFECTS) as $listed) {
            self::assertArrayHasKey($listed, $seen, "{$listed} no longer answers GET - remove it from the list");
        }
    }

    public function testDeletingACollectionIsNotAGetLink(): void
    {
        $router = self::getContainer()->get(RouterInterface::class);

        foreach (['delete_collection'] as $name) {
            foreach ($router->getRouteCollection()->all() as $routeName => $route) {
                if (($route->getDefault('_canonical_route') ?? $routeName) === $name) {
                    self::assertSame(['POST'], $route->getMethods(), $routeName);
                }
            }
        }
    }
}
