<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;

/**
 * The page loaded again after a result was edited in the window over it: which result that was, and whether the list left it
 * out because of its filters. Then base.html.twig says so in place of "Edited information has been saved." and forgets the result.
 */
final readonly class EditedResultInList
{
    /** The id of the edited result, for the next page only */
    public const string FLASH = 'edited_result';

    /** On the request of that page */
    public const string LEFT_OUT = '_edited_result_left_out';

    public function __construct(
        private RequestStack $requestStack,
    ) {
    }

    public function timeId(): null|string
    {
        $request = $this->requestStack->getMainRequest();

        if ($request === null || $request->isMethodSafe() === false || $request->hasPreviousSession() === false) {
            return null;
        }

        $session = $request->getSession();
        $edited = $session instanceof FlashBagAwareSessionInterface ? $session->getFlashBag()->peek(self::FLASH)[0] ?? null : null;

        return is_string($edited) ? $edited : null;
    }

    public function leftOutByFilter(): void
    {
        $this->requestStack->getMainRequest()?->attributes->set(self::LEFT_OUT, true);
    }
}
