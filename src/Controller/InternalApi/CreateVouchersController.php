<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use DateTimeInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Voucher;
use SpeedPuzzling\Web\EventSubscriber\InternalApiAuditSubscriber;
use SpeedPuzzling\Web\FormData\CreateVouchersFormData;
use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingSettings;
use SpeedPuzzling\Web\Value\Platform;
use SpeedPuzzling\Web\Value\VoucherType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Creates discount or free months vouchers, by the rules of the admin page (CreateVouchersFormData). The answer is the
 * only place that shows the codes; the audit log gets how many, never a code.
 */
final class CreateVouchersController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly ValidatorInterface $validator,
        private readonly ClockInterface $clock,
        private readonly StoreBillingSettings $storeBillingSettings,
    ) {
    }

    #[Route(path: '/internal-api/vouchers', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        $input = InternalApiInput::fromRequest($request, ['type', 'percentage', 'months', 'count', 'maxUses', 'validUntil', 'note']);

        $data = new CreateVouchersFormData();
        $data->type = VoucherType::tryFrom($input->string('type', required: true) ?? '');
        $data->percentage = $input->int('percentage');
        $data->months = $input->int('months');
        $data->count = $input->int('count') ?? 1;
        $data->maxUses = $input->int('maxUses') ?? 1;
        $data->validUntil = $input->date('validUntil');
        $data->note = $input->string('note');
        $input->addViolations($this->validator->validate($data));

        if ($data->validUntil !== null && $data->isNotOver($this->clock->now()) === false) {
            $input->addError('validUntil', 'is already over.');
        }

        $input->throwIfInvalid();

        /** @var array<Voucher> $vouchers */
        $vouchers = $this->messageBus->dispatch($data->toMessage())->last(HandledStamp::class)?->getResult() ?? [];
        $request->attributes->set(InternalApiAuditSubscriber::SUMMARY_ATTRIBUTE, ['vouchers' => count($vouchers), 'type' => $data->type?->value, 'percentage' => $data->percentage, 'months' => $data->months, 'maxUses' => $data->maxUses]);

        $response = new JsonResponse([
            'vouchers' => array_map(static fn (Voucher $voucher): array => [
                'id' => $voucher->id->toString(),
                'code' => $voucher->code,
                'type' => $voucher->voucherType->value,
                'percentage' => $voucher->percentageDiscount,
                'months' => $voucher->monthsValue,
                'maxUses' => $voucher->maxUses,
                'validUntil' => $voucher->validUntil->format(DateTimeInterface::ATOM),
            ], array_values($vouchers)),
            // Where a discount can be used besides the website
            'usableInApps' => $data->percentage === null ? null : [
                'ios' => in_array($data->percentage, $this->storeBillingSettings->discountsIn(Platform::Ios), true),
                'android' => in_array($data->percentage, $this->storeBillingSettings->discountsIn(Platform::Android), true),
            ],
        ], Response::HTTP_CREATED);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
