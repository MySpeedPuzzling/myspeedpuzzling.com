<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Events\GiftVouchersPurchased;
use SpeedPuzzling\Web\Exceptions\VoucherPurchaseNotFound;
use SpeedPuzzling\Web\Repository\VoucherPurchaseRepository;
use SpeedPuzzling\Web\Services\GiftVoucher\GiftVoucherLinks;
use SpeedPuzzling\Web\Services\PlayerAccountEmail;
use SpeedPuzzling\Web\Value\GiftVoucherOffer;
use SpeedPuzzling\Web\Value\ShortDate;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The buyer's vouchers by e-mail: each code with its 4 colour images (signed links - they work without signing in and
 * can be forwarded to whoever prints them) and how the recipient redeems it.
 */
#[AsMessageHandler]
readonly final class NotifyWhenGiftVouchersPurchased
{
    public function __construct(
        private VoucherPurchaseRepository $voucherPurchaseRepository,
        private PlayerAccountEmail $playerAccountEmail,
        private GiftVoucherLinks $giftVoucherLinks,
        private MailerInterface $mailer,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @throws VoucherPurchaseNotFound
     */
    public function __invoke(GiftVouchersPurchased $event): void
    {
        $purchase = $this->voucherPurchaseRepository->get($event->voucherPurchaseId->toString());

        if ($purchase->player === null) {
            return;
        }

        $email = $this->playerAccountEmail->ofPlayer($purchase->player);

        if ($email === null) {
            return;
        }

        $locale = $purchase->locale;
        $vouchers = [];

        foreach ($this->voucherPurchaseRepository->vouchersOf($purchase) as $voucher) {
            $vouchers[] = [
                'code' => $voucher->code,
                'redeemUrl' => $this->giftVoucherLinks->claimUrl($locale, $voucher->code),
                'images' => $this->giftVoucherLinks->imageUrls($voucher->id->toString()),
            ];
        }

        $message = (new TemplatedEmail())
            ->to($email)
            ->locale($locale)
            ->subject($this->translator->trans(
                'gift_vouchers_purchased.subject',
                ['%count%' => $purchase->quantity],
                domain: 'emails',
                locale: $locale,
            ))
            ->htmlTemplate('emails/gift_vouchers_purchased.html.twig')
            ->context([
                // "3 months" / "3 měsíce" / "12 měsíců" - the plural belongs to the locale, never a bare number in the text
                'monthsText' => $this->translator->trans('gift_voucher.months', ['%count%' => $purchase->months], locale: $locale),
                'vouchers' => $vouchers,
                'validUntil' => ShortDate::day($this->validUntilOf($purchase->paidAt), $locale),
                'claimUrl' => $this->giftVoucherLinks->claimUrl($locale),
                'membershipUrl' => $this->giftVoucherLinks->membershipUrl($locale),
            ]);
        $message->getHeaders()->addTextHeader('X-Transport', 'transactional');

        $this->mailer->send($message);
    }

    private function validUntilOf(\DateTimeImmutable $paidAt): \DateTimeImmutable
    {
        return $paidAt->add(new \DateInterval('P' . GiftVoucherOffer::VALIDITY_MONTHS . 'M'));
    }
}
