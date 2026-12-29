<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use SpeedPuzzling\Web\Exceptions\TooManyPuzzlesSelected;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Twig\Environment;

/**
 * More puzzles ticked than one request changes: every bulk action answers in its window that nothing was changed and how
 * many it takes (docs/features/collections/bulk-actions.md). The shelf labels are a page of their own in a new tab: there
 * the same words stand alone.
 *
 * Runs before the error listener logs the exception: an expected refusal is no Sentry issue.
 */
final readonly class TooManyPuzzlesSelectedSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private Environment $twig,
    ) {
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::EXCEPTION => ['onKernelException', 8],
        ];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $refusal = $event->getThrowable();

        if (!$refusal instanceof TooManyPuzzlesSelected) {
            return;
        }

        $template = $event->getRequest()->headers->get('Turbo-Frame') === 'modal-frame'
            ? 'puzzle_selection/too_many_modal.html.twig'
            : 'puzzle_selection/too_many.html.twig';

        $event->setResponse(new Response($this->twig->render($template, ['max' => $refusal->max]), Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
