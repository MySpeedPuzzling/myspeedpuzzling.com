<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\CompilerPass;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Test environment only: the remember-me cookie is dated by the real time again, as before Symfony 8.2.
 *
 * Symfony 8.2 hands the `clock` service to the remember-me handler and its signature hasher. The test suite runs at a
 * frozen instant (`TestClock::FROZEN_NOW`, config/services_test.php), so the cookie's expiry became the frozen instant
 * + 30 days, while the response computes the cookie's Max-Age from the real time() - once the frozen instant is more
 * than 30 days ago, every remember-me cookie is born expired and the test browser drops it. In production `clock` is
 * the real time, so both agree; without a clock both classes fall back to time() for signing and for checking.
 */
final class RememberMeOnRealTimeInTestsPass implements CompilerPassInterface
{
    /** The parent definitions of every firewall's handler and hasher, with the index of their clock argument */
    private const array CLOCK_ARGUMENTS = [
        'security.authenticator.signature_remember_me_handler' => 5,
        'security.authenticator.remember_me_signature_hasher' => 5,
    ];

    public function process(ContainerBuilder $container): void
    {
        foreach (self::CLOCK_ARGUMENTS as $id => $index) {
            if ($container->hasDefinition($id)) {
                $container->getDefinition($id)->replaceArgument($index, null);
            }
        }
    }
}
