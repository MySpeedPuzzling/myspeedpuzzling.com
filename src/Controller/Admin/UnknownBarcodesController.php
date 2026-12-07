<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetEanScanMisses;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Unknown barcodes" (docs/features/barcode-scanner/scan-misses.md): the codes players scanned that found no puzzle,
 * for moderators to find the puzzle (or add it), and what came of the ones resolved lately.
 */
final class UnknownBarcodesController extends AbstractController
{
    public function __construct(
        private readonly GetEanScanMisses $getEanScanMisses,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: '/admin/unknown-barcodes',
        name: 'admin_unknown_barcodes',
    )]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(Request $request): Response
    {
        $tab = $request->query->getString('tab') === 'resolved' ? 'resolved' : 'unknown';
        $now = $this->clock->now();

        return $this->render('admin/unknown_barcodes.html.twig', [
            'active_tab' => $tab,
            'groups' => $tab === 'resolved'
                ? $this->getEanScanMisses->resolvedSince($now->modify('-30 days'))
                : $this->getEanScanMisses->unresolved(),
            'stats' => $this->getEanScanMisses->stats($now),
        ]);
    }
}
