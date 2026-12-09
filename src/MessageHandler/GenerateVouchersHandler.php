<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Voucher;
use SpeedPuzzling\Web\Exceptions\CouldNotGenerateUniqueCode;
use SpeedPuzzling\Web\Message\GenerateVouchers;
use SpeedPuzzling\Web\Repository\VoucherRepository;
use SpeedPuzzling\Web\Services\VoucherCodeGenerator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class GenerateVouchersHandler
{
    public function __construct(
        private VoucherRepository $voucherRepository,
        private VoucherCodeGenerator $voucherCodeGenerator,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CouldNotGenerateUniqueCode
     * @return array<Voucher>
     */
    public function __invoke(GenerateVouchers $message): array
    {
        $generatedCodes = [];
        $vouchers = [];

        for ($i = 0; $i < $message->count; $i++) {
            $code = $this->voucherCodeGenerator->generate($message->codeLength, $generatedCodes);
            $generatedCodes[] = $code;

            $voucher = new Voucher(
                id: Uuid::uuid7(),
                code: $code,
                monthsValue: $message->monthsValue,
                validUntil: $message->validUntil,
                createdAt: $this->clock->now(),
                internalNote: $message->internalNote,
                voucherType: $message->voucherType,
                percentageDiscount: $message->percentageDiscount,
                maxUses: $message->maxUses,
            );

            $this->voucherRepository->save($voucher);
            $vouchers[] = $voucher;
        }

        return $vouchers;
    }
}
