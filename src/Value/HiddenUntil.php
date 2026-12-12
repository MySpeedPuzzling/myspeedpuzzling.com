<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Exceptions\InvalidHiddenUntil;

/**
 * When a hidden result is shown (docs/features/hidden-results.md §15): at a set time - a UTC instant plus the zone it
 * was typed in - or when an event starts - a round and its start as it is now (the release follows the round when it
 * moves; the start is kept as the fallback for a round deleted meanwhile).
 *
 * Every instant is whole seconds and UTC: the delayed release message names the instant it was queued for, and a
 * message is the row's live one only while that instant equals the stored `release_at`.
 */
readonly final class HiddenUntil
{
    public const int MAX_DAYS = 90;
    public const int MIN_SECONDS_AHEAD = 60;

    private function __construct(
        public DateTimeImmutable $releaseAt,
        public null|string $timezone,
        public null|string $roundId,
    ) {
    }

    /**
     * A `datetime-local` value (`2026-12-14T10:00`) typed in $zone. A local time the zone skips (a DST gap) or holds
     * twice (an overlap) follows PHP's rule; the flash says the instant it became.
     *
     * @throws InvalidHiddenUntil
     */
    public static function fromLocal(string $local, string $zone, DateTimeImmutable $now): self
    {
        $timezone = TimezoneIdentifier::normalize($zone);

        if ($timezone === null) {
            throw new InvalidHiddenUntil(InvalidHiddenUntil::UNKNOWN_ZONE);
        }

        $local = trim($local);

        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/', $local) !== 1) {
            throw new InvalidHiddenUntil(InvalidHiddenUntil::UNPARSABLE);
        }

        $format = strlen($local) === 16 ? '!Y-m-d\TH:i' : '!Y-m-d\TH:i:s';
        $parsed = DateTimeImmutable::createFromFormat($format, $local, new DateTimeZone($timezone));
        $errors = DateTimeImmutable::getLastErrors();

        if ($parsed === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new InvalidHiddenUntil(InvalidHiddenUntil::UNPARSABLE);
        }

        return self::at($parsed, $timezone, $now);
    }

    /**
     * An instant (any offset) and the zone to show it in.
     *
     * @throws InvalidHiddenUntil
     */
    public static function at(DateTimeImmutable $instant, string $timezone, DateTimeImmutable $now): self
    {
        $releaseAt = self::utcSeconds($instant);
        self::assertWithinWindow($releaseAt, $now);

        return new self($releaseAt, $timezone, null);
    }

    /**
     * When the round starts - $startsAt is its start as stored now.
     *
     * @throws InvalidHiddenUntil
     */
    public static function ofRound(string $roundId, DateTimeImmutable $startsAt, DateTimeImmutable $now): self
    {
        $releaseAt = self::utcSeconds($startsAt);
        self::assertWithinWindow($releaseAt, $now, InvalidHiddenUntil::ROUND_NOT_PICKABLE);

        return new self($releaseAt, null, strtolower($roundId));
    }

    /**
     * A stored row read back - no window check: a waiting row may be due already.
     */
    public static function stored(DateTimeImmutable $releaseAt, null|string $timezone, null|string $roundId): self
    {
        return new self(self::utcSeconds($releaseAt), $timezone, $roundId);
    }

    public function isRound(): bool
    {
        return $this->roundId !== null;
    }

    /**
     * A secret competition puzzle (docs/features/hidden-results.md §8): its hidden result is shown no earlier than the
     * reveal - the release waits for it - so the owner is told "until the puzzle is revealed" whenever the reveal comes
     * after the moment chosen, or has no moment yet ($revealsAt null: a manual or stopwatch reveal).
     */
    public static function waitsForReveal(DateTimeImmutable $releaseAt, null|DateTimeImmutable $revealsAt): bool
    {
        return $revealsAt === null || $revealsAt > $releaseAt;
    }

    public static function latestAllowed(DateTimeImmutable $now): DateTimeImmutable
    {
        return self::utcSeconds($now)->modify('+' . self::MAX_DAYS . ' days');
    }

    public static function earliestAllowed(DateTimeImmutable $now): DateTimeImmutable
    {
        return self::utcSeconds($now)->modify('+' . self::MIN_SECONDS_AHEAD . ' seconds');
    }

    public static function utcSeconds(DateTimeImmutable $instant): DateTimeImmutable
    {
        return (new DateTimeImmutable('@' . $instant->getTimestamp()))->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * @throws InvalidHiddenUntil
     */
    private static function assertWithinWindow(DateTimeImmutable $releaseAt, DateTimeImmutable $now, null|string $reason = null): void
    {
        if ($releaseAt < self::earliestAllowed($now)) {
            throw new InvalidHiddenUntil($reason ?? InvalidHiddenUntil::TOO_SOON);
        }

        if ($releaseAt > self::latestAllowed($now)) {
            throw new InvalidHiddenUntil($reason ?? InvalidHiddenUntil::TOO_LATE);
        }
    }
}
