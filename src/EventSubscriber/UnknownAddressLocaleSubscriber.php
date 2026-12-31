<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use SpeedPuzzling\Web\Services\PreferredLocale;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A page's language comes with its route. An address no route knows has none, so its "Page not found" spoke English also under
 * /de/…: the language is read from the beginning of the address here. Only from there, never from the visitor, so everybody gets
 * the same page. Our Czech addresses begin without a language: an unknown one cannot be told from any other and stays English.
 */
final class UnknownAddressLocaleSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        // Before ErrorListener makes the page (priority -128): it takes the language over from this request
        return [KernelEvents::EXCEPTION => 'onKernelException'];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $request = $event->getRequest();

        if ($event->isMainRequest() === false || $request->attributes->has('_route')) {
            return;
        }

        $language = explode('/', $request->getPathInfo(), 3)[1] ?? '';

        if (in_array($language, PreferredLocale::LOCALES, true)) {
            $request->setLocale($language);
        }
    }
}
