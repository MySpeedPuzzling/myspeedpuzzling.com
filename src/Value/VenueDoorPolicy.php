<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How strict the online venue's door is (docs/features/online-competitions/venue.md §3 "As built: the door") - stored on
 * the venue (its default, `online_venue.door`) and, optionally, on one event (`competition.online_door`, null = the
 * venue's). Five switches:
 * - $who: what happens to a name the list does not have (VenueDoorWho);
 * - $passcode: who types the passcode (VenueDoorPasscode);
 * - $qrSkipsPasscode: the venue's QR code (its door key, VenueDoorKeys) counts as recognised - only where the passcode is
 *   asked of strangers only;
 * - $rememberDays: a device (a guest's signed cookie) or an account that checked in here counts as recognised for that
 *   many days, across the venue's events - 0 = off;
 * - $accountRequired: no guests at all - every guest path of the venue is closed.
 * What it never changes (the invariants, venue.md): a typed name never opens a place linked to an account, a
 * substitute always waits for a host, a closed venue lets nobody in, guests keep Turnstile and the limits.
 */
final readonly class VenueDoorPolicy
{
    public const int REMEMBER_DAYS = 60;

    public function __construct(
        public VenueDoorWho $who,
        public VenueDoorPasscode $passcode,
        public bool $qrSkipsPasscode,
        public int $rememberDays,
        public bool $accountRequired,
    ) {
    }

    public static function mostSecure(): self
    {
        return new self(VenueDoorWho::ListOnly, VenueDoorPasscode::Everyone, false, 0, true);
    }

    /**
     * Jan's default (2026-12-21) - for new venues, for every venue there was before the switches, and the February tests
     */
    public static function balanced(): self
    {
        return new self(VenueDoorWho::ListAndAsked, VenueDoorPasscode::Strangers, true, self::REMEMBER_DAYS, false);
    }

    public static function mostConvenient(): self
    {
        return new self(VenueDoorWho::Anyone, VenueDoorPasscode::Nobody, true, self::REMEMBER_DAYS, false);
    }

    public function preset(): VenueDoorPreset
    {
        foreach (VenueDoorPreset::offered() as $preset) {
            if ($this->equals($preset->policy())) {
                return $preset;
            }
        }

        return VenueDoorPreset::Custom;
    }

    public function equals(null|self $other): bool
    {
        return $other !== null && $this->toArray() === $other->toArray();
    }

    public function remembers(): bool
    {
        return $this->rememberDays > 0;
    }

    /**
     * Whether a guest may check in at all
     */
    public function takesGuests(): bool
    {
        return $this->accountRequired === false;
    }

    /**
     * The venue's QR code stands for the passcode
     */
    public function qrCounts(): bool
    {
        return $this->qrSkipsPasscode && $this->passcode === VenueDoorPasscode::Strangers;
    }

    /**
     * Whether this person types the passcode - hosts never
     */
    public function asksPasscodeOf(VenueDoorProof $proof): bool
    {
        if ($proof === VenueDoorProof::Host) {
            return false;
        }

        return match ($this->passcode) {
            VenueDoorPasscode::Everyone => true,
            VenueDoorPasscode::Nobody => false,
            VenueDoorPasscode::Strangers => $proof === VenueDoorProof::None,
        };
    }

    /**
     * @return array{who: string, passcode: string, qr: bool, remember_days: int, account: bool}
     */
    public function toArray(): array
    {
        return [
            'who' => $this->who->value,
            'passcode' => $this->passcode->value,
            'qr' => $this->qrSkipsPasscode,
            'remember_days' => $this->rememberDays,
            'account' => $this->accountRequired,
        ];
    }

    /**
     * The door card's answer (templates/online_venue/_door_fields.html.twig): a preset is that preset, whatever the
     * switches under "More options" say; Custom reads the switches - one a request does not know is Balanced's. A
     * request without a preset it knows is Custom too: what it sent is what it gets, never a silent Balanced
     *
     * @param array<mixed> $form
     */
    public static function fromForm(array $form): self
    {
        $preset = is_string($form['preset'] ?? null) ? VenueDoorPreset::tryFrom($form['preset']) : null;
        $policy = ($preset ?? VenueDoorPreset::Custom)->policy();

        if ($policy !== null) {
            return $policy;
        }

        $balanced = self::balanced();
        $who = is_string($form['who'] ?? null) ? VenueDoorWho::tryFrom($form['who']) : null;
        $passcode = is_string($form['passcode'] ?? null) ? VenueDoorPasscode::tryFrom($form['passcode']) : null;

        return new self(
            $who ?? $balanced->who,
            $passcode ?? $balanced->passcode,
            ($form['qr'] ?? null) === '1',
            ($form['remember'] ?? null) === '1' ? self::REMEMBER_DAYS : 0,
            ($form['account'] ?? null) === '1',
        );
    }

    /**
     * What a column holds - anything it does not know is Balanced's, so a damaged value never opens the door wider than
     * the default
     *
     * @param array<mixed> $stored
     */
    public static function fromArray(array $stored): self
    {
        $balanced = self::balanced();
        $who = is_string($stored['who'] ?? null) ? VenueDoorWho::tryFrom($stored['who']) : null;
        $passcode = is_string($stored['passcode'] ?? null) ? VenueDoorPasscode::tryFrom($stored['passcode']) : null;
        $days = $stored['remember_days'] ?? null;

        return new self(
            $who ?? $balanced->who,
            $passcode ?? $balanced->passcode,
            is_bool($stored['qr'] ?? null) ? $stored['qr'] : $balanced->qrSkipsPasscode,
            is_int($days) && $days >= 0 && $days <= self::REMEMBER_DAYS ? $days : $balanced->rememberDays,
            is_bool($stored['account'] ?? null) ? $stored['account'] : $balanced->accountRequired,
        );
    }
}
