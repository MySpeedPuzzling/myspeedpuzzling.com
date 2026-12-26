<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Attribute\NotInNativeApp;
use SpeedPuzzling\Web\Value\GiftVoucherCurrency;
use SpeedPuzzling\Web\Value\GiftVoucherOffer;
use SpeedPuzzling\Web\Value\PriceText;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The gift page (docs/features/gift-vouchers.md "Flow" 1): public so it can be shared; buying needs an account.
 */
#[NotInNativeApp]
final class GiftMembershipController extends AbstractController
{
    #[Route(
        path: [
            'cs' => '/darkovy-poukaz-clenstvi',
            'en' => '/en/gift-membership',
            'es' => '/es/regalar-membresia',
            'ja' => '/ja/メンバーシップギフト',
            'fr' => '/fr/offrir-adhesion',
            'de' => '/de/mitgliedschaft-verschenken',
        ],
        name: 'gift_membership',
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $currency = GiftVoucherCurrency::forLocale($request->getLocale());
        $written = static fn (int $minorUnits): string => PriceText::of($minorUnits / 100, strtoupper($currency->value), $request->getLocale());
        $offers = [];

        foreach (GiftVoucherOffer::cases() as $offer) {
            $amount = $offer->amount($currency);

            $offers[] = [
                'months' => $offer->months(),
                'price' => $written($amount),
                'per_month' => $written((int) round($amount / $offer->months())),
                'saves' => $offer->savesMoney(),
            ];
        }

        $selected = GiftVoucherOffer::fromMonths($request->query->getInt('months')) ?? GiftVoucherOffer::SixMonths;

        return $this->render('gift_membership.html.twig', [
            'offers' => $offers,
            'selected_months' => $selected->months(),
            'max_quantity' => GiftVoucherOffer::MAX_QUANTITY,
            'validity_years' => intdiv(GiftVoucherOffer::VALIDITY_MONTHS, 12),
        ]);
    }
}
