<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Membership;
use SpeedPuzzling\Web\Entity\MembershipDay;
use SpeedPuzzling\Web\Message\RecordMembershipDays;
use SpeedPuzzling\Web\Repository\MembershipDayRepository;
use SpeedPuzzling\Web\Repository\MembershipRepository;
use SpeedPuzzling\Web\Value\BillingSource;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One membership_day row per player who was a member at some moment of the day (docs/features/membership-days.md),
 * with what made them one. Read from today's `membership` columns: they only ever move a membership's end forward
 * or end it, so for yesterday they still say whether it reached into the day. A day further back is not reliable
 * (a lapsed and renewed subscription forgets the gap), so only the cron's yesterday is the record of truth.
 *
 * Returns how many rows were written.
 */
#[AsMessageHandler]
readonly final class RecordMembershipDaysHandler
{
    public function __construct(
        private MembershipRepository $membershipRepository,
        private MembershipDayRepository $membershipDayRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RecordMembershipDays $message): int
    {
        $from = new DateTimeImmutable($message->day->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d'), new DateTimeZone('UTC'));
        $to = $from->modify('+1 day');
        $recorded = $this->membershipDayRepository->recordedPlayerIds($from);
        $now = $this->clock->now();
        $written = 0;

        foreach ($this->membershipRepository->activeDuring($from, $to) as $membership) {
            $playerId = $membership->player->id->toString();

            if (isset($recorded[$playerId])) {
                continue;
            }

            $this->membershipDayRepository->save(new MembershipDay(
                id: Uuid::uuid7(),
                player: $membership->player,
                day: $from,
                paid: self::paid($membership, $from),
                trial: self::trial($membership, $from, $to),
                granted: self::granted($membership, $from, $to),
                recordedAt: $now,
                billedBy: self::billedBy($membership, $from),
            ));
            $recorded[$playerId] = true;
            $written++;
        }

        return $written;
    }

    // The subscription columns (Stripe or an app store), read the way activeMembership reads them
    private static function paid(Membership $membership, DateTimeImmutable $from): bool
    {
        $subscriptionEnds = $membership->endsAt ?? $membership->billingPeriodEndsAt;

        return $subscriptionEnds !== null && $subscriptionEnds > $from;
    }

    private static function billedBy(Membership $membership, DateTimeImmutable $from): null|BillingSource
    {
        if (!self::paid($membership, $from)) {
            return null;
        }

        $storeSubscription = $membership->storeSubscription;

        if ($storeSubscription === null) {
            return BillingSource::Stripe;
        }

        return $storeSubscription->environment === StoreEnvironment::Production ? $storeSubscription->store->billingSource() : null;
    }

    private static function trial(Membership $membership, DateTimeImmutable $from, DateTimeImmutable $to): bool
    {
        return $membership->trialStartedAt !== null
            && $membership->trialEndsAt !== null
            && $membership->trialStartedAt < $to
            && $membership->trialEndsAt > $from;
    }

    // granted_until beyond the trial (a trial is a grant too - FreeTrial), on the part of the day after the trial
    private static function granted(Membership $membership, DateTimeImmutable $from, DateTimeImmutable $to): bool
    {
        if ($membership->grantedUntil === null || $membership->grantedUntil <= $from) {
            return false;
        }

        if ($membership->trialEndsAt === null) {
            return true;
        }

        return $membership->grantedUntil > $membership->trialEndsAt && $to > $membership->trialEndsAt;
    }
}
