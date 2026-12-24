<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\VoucherNotFound;
use SpeedPuzzling\Web\Repository\VoucherRepository;
use SpeedPuzzling\Web\Services\GenerateVoucherImage;
use SpeedPuzzling\Web\Services\GiftVoucher\GiftVoucherLinks;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The printable picture of a bought gift voucher (docs/features/gift-vouchers.md "Voucher image"), in one of 4 colours.
 * Signed links only - the picture carries the code. A voucher that can not be redeemed anymore answers 410 with a page
 * that says why. Not #[NotInNativeApp]: a picture redeems and sells nothing (like VoucherImageController), and the
 * apps never link to it - the buyer's e-mail and the web membership page do.
 */
final class GiftVoucherImageController extends AbstractController
{
    public function __construct(
        readonly private VoucherRepository $voucherRepository,
        readonly private GenerateVoucherImage $generateVoucherImage,
        readonly private UriSigner $uriSigner,
        readonly private ClockInterface $clock,
    ) {
    }

    #[Route(
        path: '/gift-voucher/{voucherId}/voucher-{variant}.png',
        name: 'gift_voucher_image',
        requirements: ['variant' => '[1-4]'],
        defaults: [UserLocaleListener::SPEAKS_PLAYER_LOCALE => true],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $voucherId, int $variant): Response
    {
        if (!$this->uriSigner->checkRequest($request)) {
            throw $this->createNotFoundException();
        }

        try {
            $voucher = $this->voucherRepository->get($voucherId);
        } catch (VoucherNotFound) {
            throw $this->createNotFoundException();
        }

        if (!$voucher->isBoughtGift()) {
            throw $this->createNotFoundException();
        }

        $headers = [
            // The code is a bearer secret - never in a shared cache, never indexed
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex',
        ];

        if (!$voucher->isAvailable($this->clock->now())) {
            return $this->render('gift_voucher_gone.html.twig', [
                'reason' => match (true) {
                    $voucher->isUsed() => 'redeemed',
                    $voucher->isRevoked() => 'revoked',
                    default => 'expired',
                },
            ], new Response(status: Response::HTTP_GONE, headers: $headers));
        }

        $months = (int) $voucher->monthsValue;
        $colour = GiftVoucherLinks::COLOURS[$variant];

        return new Response($this->generateVoucherImage->generate($voucher, $variant), Response::HTTP_OK, $headers + [
            'Content-Type' => 'image/png',
            'Content-Disposition' => sprintf('inline; filename="myspeedpuzzling-gift-voucher-%d-months-%s.png"', $months, $colour),
        ]);
    }
}
