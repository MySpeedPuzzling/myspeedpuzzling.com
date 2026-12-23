<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\GuestRegistration;
use SpeedPuzzling\Web\Value\GuestRegistrationForm;
use Symfony\Component\HttpFoundation\Request;

/**
 * "Check your e-mail" survives a reload (docs/features/competitions-management/registration.md "Without an account"): a
 * phone loads the tab again after the visit to the mail app. What was sent is kept in this browser's session, for one
 * event, as long as the link in the e-mail lives - and is gone once the person confirms here or starts anew, so the next
 * one at a shared computer does not read it. One browser remembers the last MOST events.
 */
readonly final class GuestRegistrationMemo
{
    private const string SENT = 'guest_registration_sent';
    private const string START = 'guest_registration_start';
    private const int MOST = 5;

    public function __construct(
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param bool $isAsked false = a robot: answered like everybody else, nothing was sent and nothing ever will be
     */
    public function rememberSent(Request $request, string $competitionId, GuestRegistrationForm $form, bool $isAsked): void
    {
        $sent = $this->sent($request);
        unset($sent[strtolower($competitionId)]);
        $sent[strtolower($competitionId)] = [
            'form' => [mb_substr($form->name, 0, 200), mb_substr($form->email, 0, 254), mb_substr($form->country, 0, 2), array_slice($form->roundIds, 0, 500), mb_substr($form->divisionId, 0, 36)],
            'at' => $this->clock->now()->getTimestamp(),
            'asked' => $isAsked,
        ];
        $request->getSession()->set(self::SENT, array_slice($sent, -self::MOST, preserve_keys: true));
    }

    public function sentForm(Request $request, string $competitionId): null|GuestRegistrationForm
    {
        $sent = $this->sent($request)[strtolower($competitionId)] ?? null;

        return $sent === null ? null : new GuestRegistrationForm(...$sent['form']);
    }

    public function isAsked(Request $request, string $competitionId): bool
    {
        return $this->sent($request)[strtolower($competitionId)]['asked'] ?? false;
    }

    /**
     * @param null|GuestRegistrationForm $start what the empty form begins with, once
     */
    public function startAnew(Request $request, string $competitionId, null|GuestRegistrationForm $start = null): void
    {
        $sent = $this->sent($request);
        unset($sent[strtolower($competitionId)]);

        if ($request->hasPreviousSession()) {
            $request->getSession()->set(self::SENT, $sent);
        }

        if ($start !== null) {
            $request->getSession()->set(self::START, [strtolower($competitionId), [$start->name, $start->email, $start->country, $start->roundIds, $start->divisionId]]);
        }
    }

    public function takeStart(Request $request, string $competitionId): null|GuestRegistrationForm
    {
        /** @var null|array{string, array{string, string, string, list<string>, string}} $start */
        $start = $request->hasPreviousSession() ? $request->getSession()->remove(self::START) : null;

        return $start !== null && $start[0] === strtolower($competitionId) ? new GuestRegistrationForm(...$start[1]) : null;
    }

    /**
     * @return array<string, array{form: array{string, string, string, list<string>, string}, at: int, asked: bool}> event id => what was sent
     */
    private function sent(Request $request): array
    {
        if ($request->hasPreviousSession() === false) {
            return [];
        }

        /** @var array<string, array{form: array{string, string, string, list<string>, string}, at: int, asked: bool}> $sent */
        $sent = $request->getSession()->get(self::SENT, []);
        $dead = $this->clock->now()->getTimestamp() - GuestRegistration::CONFIRM_WITHIN_HOURS * 3600;

        return array_filter($sent, static fn (array $one): bool => $one['at'] > $dead);
    }
}
