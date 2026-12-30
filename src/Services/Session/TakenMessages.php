<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Session;

use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The one-time messages as they lay in the session before this page took the first of them, so a page that will never be
 * shown can put them back (PageLoadedAgainSubscriber). They belong to one request: the next one may be another person's.
 */
final class TakenMessages implements ResetInterface
{
    /** @var null|array<mixed> */
    private null|array $before = null;

    /**
     * @param array<mixed> $messages kind => messages
     */
    public function aboutToTake(array $messages): void
    {
        $this->before ??= $messages;
    }

    public function isSomethingGone(FlashBagInterface $bag): bool
    {
        $now = $bag->peekAll();

        foreach ($this->before ?? [] as $kind => $messages) {
            if (self::missing((array) $messages, (array) ($now[$kind] ?? [])) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * As they were, in their order; what the page itself added since stands after them
     */
    public function putBack(FlashBagInterface $bag): void
    {
        $all = $this->before ?? [];

        foreach ($bag->peekAll() as $kind => $messages) {
            $there = (array) ($all[$kind] ?? []);
            $all[$kind] = [...$there, ...self::missing((array) $messages, $there)];
        }

        $bag->setAll($all);
        $this->reset();
    }

    public function reset(): void
    {
        $this->before = null;
    }

    /**
     * @param array<mixed> $messages
     * @param array<mixed> $in
     *
     * @return list<mixed>
     */
    private static function missing(array $messages, array $in): array
    {
        return array_values(array_filter($messages, static fn (mixed $message): bool => !in_array($message, $in, false)));
    }
}
