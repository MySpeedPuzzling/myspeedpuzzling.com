<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Session;

use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Every session of the site keeps its one-time messages in a NotingFlashBag. Same name and place in the session as
 * Symfony's own, so sessions written before are read as they are.
 */
#[AsDecorator('session.factory')]
final readonly class NotingSessionFactory implements SessionFactoryInterface
{
    public function __construct(
        private SessionFactoryInterface $inner,
        private TakenMessages $taken,
    ) {
    }

    public function createSession(): SessionInterface
    {
        $session = $this->inner->createSession();
        $session->registerBag(new NotingFlashBag($this->taken));

        return $session;
    }
}
