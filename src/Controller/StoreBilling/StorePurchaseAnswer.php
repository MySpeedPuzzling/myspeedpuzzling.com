<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\StoreBilling;

use SpeedPuzzling\Web\Value\StoreRecordResult;
use SpeedPuzzling\Web\Value\StoreRecordStatus;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The attach answer of the bridge contract (H §15.3 step 4): `{"result": …}` - `active`, `pending`, `inactive`,
 * `other_account`, `stripe_alive`, `other_store_alive`, `failed`. The page shows the translated message (WP4); never
 * an id or a token.
 */
final class StorePurchaseAnswer
{
    public static function of(StoreRecordResult $result): JsonResponse
    {
        $answer = match ($result->status) {
            StoreRecordStatus::DeletedPlayer, StoreRecordStatus::UnknownAccount => StoreRecordStatus::OtherAccount->value,
            default => $result->status->value,
        };

        return new JsonResponse(['result' => $answer]);
    }

    /**
     * The store has nothing to attach (it does not know the purchase) - "no active subscription" / on restore "nothing
     * found"
     */
    public static function inactive(): JsonResponse
    {
        return new JsonResponse(['result' => StoreRecordStatus::Inactive->value]);
    }

    public static function failed(int $status = Response::HTTP_SERVICE_UNAVAILABLE): JsonResponse
    {
        return new JsonResponse(['result' => 'failed'], $status);
    }
}
