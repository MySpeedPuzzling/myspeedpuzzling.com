<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use DateTimeImmutable;
use SpeedPuzzling\Web\Message\GenerateVouchers;
use SpeedPuzzling\Web\Value\VoucherType;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * New vouchers from the admin page or the internal API - one set of rules for both. Lifetime vouchers stay with the
 * console command: a free membership for life is not one click or one request away.
 */
final class CreateVouchersFormData
{
    public const int MAX_COUNT = 200;
    public const int MAX_USES = 1_000_000;

    #[Assert\NotNull(message: 'is required: percentage_discount or free_months.')]
    public null|VoucherType $type = VoucherType::PercentageDiscount;

    #[Assert\Range(min: 1, max: 100)]
    public null|int $percentage = null;

    #[Assert\Range(min: 1, max: 24)]
    public null|int $months = null;

    #[Assert\NotNull]
    #[Assert\Range(min: 1, max: self::MAX_COUNT)]
    public null|int $count = 1;

    /** How many players can claim one code */
    #[Assert\NotNull]
    #[Assert\Range(min: 1, max: self::MAX_USES)]
    public null|int $maxUses = 1;

    /** The last day the code can be claimed and used */
    #[Assert\NotNull]
    public null|DateTimeImmutable $validUntil = null;

    #[Assert\Length(max: 255)]
    public null|string $note = null;

    #[Assert\Callback]
    public function validateValue(ExecutionContextInterface $context): void
    {
        if ($this->type === VoucherType::Lifetime) {
            $context->buildViolation('Lifetime vouchers are created only with the console command.')->atPath('type')->addViolation();

            return;
        }

        $isDiscount = $this->type === VoucherType::PercentageDiscount;

        if ($isDiscount && $this->percentage === null) {
            $context->buildViolation('A discount needs its percentage.')->atPath('percentage')->addViolation();
        }

        if ($isDiscount && $this->months !== null) {
            $context->buildViolation('A discount has no months.')->atPath('months')->addViolation();
        }

        if ($this->type === VoucherType::FreeMonths && $this->months === null) {
            $context->buildViolation('Free months need their number.')->atPath('months')->addViolation();
        }

        if ($this->type === VoucherType::FreeMonths && $this->percentage !== null) {
            $context->buildViolation('Free months have no percentage.')->atPath('percentage')->addViolation();
        }

        // The claim handler gives a free months code to one player only
        if ($this->type === VoucherType::FreeMonths && $this->maxUses !== null && $this->maxUses !== 1) {
            $context->buildViolation('A free months code works once - create more codes instead.')->atPath('maxUses')->addViolation();
        }
    }

    public function isNotOver(DateTimeImmutable $now): bool
    {
        return $this->validUntil !== null && $this->validUntil->format('Y-m-d') >= $now->format('Y-m-d');
    }

    public function toMessage(): GenerateVouchers
    {
        assert($this->type !== null && $this->count !== null && $this->maxUses !== null && $this->validUntil !== null);

        return new GenerateVouchers(
            count: $this->count,
            validUntil: $this->validUntil->setTime(23, 59, 59),
            voucherType: $this->type,
            monthsValue: $this->months,
            percentageDiscount: $this->percentage,
            maxUses: $this->maxUses,
            internalNote: $this->note,
        );
    }
}
