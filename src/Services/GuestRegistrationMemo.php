<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Cache\CacheItemPoolInterface;
use SpeedPuzzling\Web\Entity\GuestRegistration;
use SpeedPuzzling\Web\Value\GuestRegistrationForm;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use Symfony\Component\HttpFoundation\Request;

/**
 * "Check your e-mail" survives a reload (docs/features/competitions-management/registration.md "Without an account"): a
 * phone loads the tab again after the visit to the mail app. A session lives for weeks and goes on with whoever signs in, so
 * the name and the address are never in it - it holds a random key, and what was typed waits in a cache pool that forgets it
 * when the link in the e-mail dies. It is gone before that once the person confirms, cancels, starts anew or signs in here,
 * so the next one at a shared computer does not read it. One browser remembers the last MOST events. An entry the cache lost
 * means the empty form.
 */
readonly final class GuestRegistrationMemo
{
    private const string SESSION_KEY = 'guest_registration_memo';
    private const int LIFETIME = GuestRegistration::CONFIRM_WITHIN_HOURS * 3600;
    private const int MOST = 5;

    public function __construct(
        private CacheItemPoolInterface $guestRegistrationMemoCache,
    ) {
    }

    /**
     * @param bool $isAsked false = a robot: answered like everybody else, nothing was sent and nothing ever will be
     */
    public function rememberSent(Request $request, string $competitionId, GuestRegistrationForm $form, bool $isAsked): void
    {
        $key = $this->keyOf($request) ?? $this->newKey($request);
        $events = [...array_diff($this->events($key), [strtolower($competitionId)]), strtolower($competitionId)];

        foreach (array_slice($events, 0, -self::MOST) as $oneTooMany) {
            $this->guestRegistrationMemoCache->deleteItem(self::sentKey($key, $oneTooMany));
        }

        $this->keep(self::eventsKey($key), array_slice($events, -self::MOST));
        $this->keep(self::sentKey($key, $competitionId), ['form' => self::typed($form), 'asked' => $isAsked]);
    }

    public function sentForm(Request $request, string $competitionId): null|GuestRegistrationForm
    {
        $sent = $this->sent($request, $competitionId);

        return $sent === null ? null : self::form($sent['form']);
    }

    public function isAsked(Request $request, string $competitionId): bool
    {
        return $this->sent($request, $competitionId)['asked'] ?? false;
    }

    /**
     * @param null|GuestRegistrationForm $start what the empty form begins with, once
     */
    public function startAnew(Request $request, string $competitionId, null|GuestRegistrationForm $start = null): void
    {
        $key = $this->keyOf($request);

        if ($key !== null) {
            $this->guestRegistrationMemoCache->deleteItem(self::sentKey($key, $competitionId));
        }

        if ($start !== null) {
            $this->keep(self::startKey($key ?? $this->newKey($request)), ['event' => strtolower($competitionId), 'form' => self::typed($start)]);
        }
    }

    public function takeStart(Request $request, string $competitionId): null|GuestRegistrationForm
    {
        $key = $this->keyOf($request);

        if ($key === null) {
            return null;
        }

        /** @var null|array{event: string, form: array{0: string, 1: string, 2: string, 3: list<string>, 4: string, 5?: bool, 6?: string, 7?: null|array<mixed>, 8?: null|array<mixed>}} $start */
        $start = $this->guestRegistrationMemoCache->getItem(self::startKey($key))->get();
        $this->guestRegistrationMemoCache->deleteItem(self::startKey($key));

        return $start !== null && $start['event'] === strtolower($competitionId) ? self::form($start['form']) : null;
    }

    /** Everything this browser remembers - with an account the join page is theirs */
    public function forgetAll(Request $request): void
    {
        $key = $this->keyOf($request);

        if ($key === null) {
            return;
        }

        $this->guestRegistrationMemoCache->deleteItems([
            self::eventsKey($key),
            self::startKey($key),
            ...array_map(static fn (string $event): string => self::sentKey($key, $event), $this->events($key)),
        ]);
        $request->getSession()->remove(self::SESSION_KEY);
    }

    /**
     * @return null|array{form: array{0: string, 1: string, 2: string, 3: list<string>, 4: string, 5?: bool, 6?: string, 7?: null|array<mixed>, 8?: null|array<mixed>}, asked: bool}
     */
    private function sent(Request $request, string $competitionId): null|array
    {
        $key = $this->keyOf($request);

        if ($key === null) {
            return null;
        }

        /** @var null|array{form: array{0: string, 1: string, 2: string, 3: list<string>, 4: string, 5?: bool, 6?: string, 7?: null|array<mixed>, 8?: null|array<mixed>}, asked: bool} $sent */
        $sent = $this->guestRegistrationMemoCache->getItem(self::sentKey($key, $competitionId))->get();

        return $sent;
    }

    /**
     * @return list<string> the events asked at, the last one last
     */
    private function events(string $key): array
    {
        /** @var null|list<string> $events */
        $events = $this->guestRegistrationMemoCache->getItem(self::eventsKey($key))->get();

        return $events ?? [];
    }

    /**
     * @param array<mixed> $value
     */
    private function keep(string $itemKey, array $value): void
    {
        $item = $this->guestRegistrationMemoCache->getItem($itemKey);
        $item->set($value);
        $item->expiresAfter(self::LIFETIME);

        $this->guestRegistrationMemoCache->save($item);
    }

    /**
     * Plain values, not the object, a new one at the end: one kept before a deploy that changes the form is still read
     *
     * @return array{0: string, 1: string, 2: string, 3: list<string>, 4: string, 5?: bool, 6?: string, 7?: null|array<mixed>, 8?: null|array<mixed>}
     */
    private static function typed(GuestRegistrationForm $form): array
    {
        return [mb_substr($form->name, 0, 200), mb_substr($form->email, 0, 254), mb_substr($form->country, 0, 2), array_slice($form->roundIds, 0, 500), mb_substr($form->divisionId, 0, 36), $form->privacyTicked, mb_substr($form->phone, 0, 64), $form->ownAnswers->cut()->toStored(), $form->teams->cut()->toStored()];
    }

    /**
     * @param array{0: string, 1: string, 2: string, 3: list<string>, 4: string, 5?: bool, 6?: string, 7?: null|array<mixed>, 8?: null|array<mixed>} $typed
     */
    private static function form(array $typed): GuestRegistrationForm
    {
        return new GuestRegistrationForm($typed[0], $typed[1], $typed[2], $typed[3], $typed[4], $typed[5] ?? false, $typed[6] ?? '', RegistrationOwnAnswers::fromStored($typed[7] ?? null), RegistrationOwnAnswers::fromStored($typed[8] ?? null));
    }

    private function keyOf(Request $request): null|string
    {
        $key = $request->hasPreviousSession() ? $request->getSession()->get(self::SESSION_KEY) : null;

        return is_string($key) ? $key : null;
    }

    private function newKey(Request $request): string
    {
        $key = bin2hex(random_bytes(16));
        $request->getSession()->set(self::SESSION_KEY, $key);

        return $key;
    }

    private static function sentKey(string $key, string $competitionId): string
    {
        return 'sent_' . $key . '_' . strtolower($competitionId);
    }

    private static function startKey(string $key): string
    {
        return 'start_' . $key;
    }

    private static function eventsKey(string $key): string
    {
        return 'events_' . $key;
    }
}
