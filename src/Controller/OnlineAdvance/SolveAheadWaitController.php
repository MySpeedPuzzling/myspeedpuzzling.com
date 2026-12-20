<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineAdvance;

use SpeedPuzzling\Web\Repository\OnlineAdvanceRequestRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineOrganiserApi;
use SpeedPuzzling\Web\Value\OnlineAdvanceRequestStatus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The wait for a host's yes after the private address (venue-parts.md §7) - its own secret address, so a phone that was
 * closed comes back to it. A yes leads to the personal link, a no is said without a reason. With `Accept: application/json`
 * only whether it is answered (online_venue_wait_controller.js asks every few seconds).
 */
final class SolveAheadWaitController extends AbstractController
{
    public function __construct(
        private readonly OnlineAdvanceRequestRepository $requestRepository,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/resit-predem/cekani/{waitToken}',
            'en' => '/en/solve-ahead/wait/{waitToken}',
            'es' => '/es/solve-ahead/wait/{waitToken}',
            'ja' => '/ja/solve-ahead/wait/{waitToken}',
            'fr' => '/fr/solve-ahead/wait/{waitToken}',
            'de' => '/de/solve-ahead/wait/{waitToken}',
        ],
        name: 'online_advance_wait',
        requirements: ['waitToken' => '[1-9A-HJ-NP-Za-km-z]{22}'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $waitToken): Response
    {
        $asked = $this->requestRepository->findByWaitToken($waitToken);

        if (OnlineOrganiserApi::wantsJson($request)) {
            $response = new JsonResponse(['status' => $asked?->status === OnlineAdvanceRequestStatus::Pending ? 'pending' : 'answered']);
        } elseif ($asked === null) {
            $response = $this->render('online_advance/not_found.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND));
        } elseif ($asked->status === OnlineAdvanceRequestStatus::Admitted && $asked->participant?->deletedAt === null && $asked->participant?->onlineToken !== null) {
            $response = $this->redirectToRoute('compete_page', ['token' => $asked->participant->onlineToken], Response::HTTP_SEE_OTHER);
        } else {
            $response = $this->render('online_advance/wait.html.twig', [
                'asked' => $asked,
                'is_pending' => $asked->status === OnlineAdvanceRequestStatus::Pending,
                'page_url' => $this->generateUrl('online_advance_wait', ['waitToken' => $waitToken]),
            ]);
        }

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'same-origin');

        return $response;
    }
}
