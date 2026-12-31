<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Stopwatch;

use SpeedPuzzling\Web\EventSubscriber\NativeAuthPageSubscriber;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The address of a shared stopwatch's QR code (docs/features/stopwatch.md "The join address"): one for all languages, a
 * token of 32 lower-case hex characters. The address comes before joining does, because the Android app compiles the links it
 * opens into its build (1.6.0). No code exists yet, so every one of them is told to be no longer valid; nothing is looked up.
 *
 * Whoever has a code may join: the address is private like an account link's (OnlineTokenRedactor, PrivateAddress by the
 * name `{token}`), never cached (NativeAuthPageSubscriber) and never sent to another site.
 */
final class JoinStopwatchController extends AbstractController
{
    #[Route(
        path: '/s/{token}',
        name: 'stopwatch_join',
        // Looser than a token on purpose: a link cut short or with something behind it gets this page, not a bare 404
        requirements: ['token' => '[0-9a-zA-Z]{1,128}'],
        defaults: [NativeAuthPageSubscriber::ROUTE_DEFAULT => true, UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['GET'],
    )]
    public function __invoke(): Response
    {
        $response = $this->render('stopwatch_join_dead_code.html.twig');
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
