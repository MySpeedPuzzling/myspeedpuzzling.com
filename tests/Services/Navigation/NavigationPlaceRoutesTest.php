<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Navigation;

use SpeedPuzzling\Web\Services\Navigation\NavigationPlace;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * NavigationPlace maps pages by their route names: a renamed route would lose its place (no active tab, no active
 * desktop link) without any other test noticing - so every listed name and prefix must name a real route.
 */
final class NavigationPlaceRoutesTest extends KernelTestCase
{
    public function testEveryListedRouteAndPrefixExists(): void
    {
        self::bootKernel();
        $router = self::getContainer()->get(RouterInterface::class);

        $names = [];

        foreach ($router->getRouteCollection()->all() as $name => $route) {
            $canonical = $route->getDefault('_canonical_route');
            $names[is_string($canonical) ? $canonical : $name] = true;
        }

        $names = array_keys($names);
        $listed = NavigationPlace::listedRoutes();

        foreach ($listed['names'] as $listedName) {
            self::assertContains($listedName, $names, "NavigationPlace lists the route '{$listedName}', which does not exist");
        }

        foreach ($listed['prefixes'] as $prefix) {
            $matching = array_filter($names, static fn (string $name): bool => str_starts_with($name, $prefix));
            self::assertNotEmpty($matching, "NavigationPlace lists the prefix '{$prefix}', which no route starts with");
        }
    }
}
