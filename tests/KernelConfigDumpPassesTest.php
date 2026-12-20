<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\SymfonyApplicationKernel;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * SymfonyApplicationKernel::build() drops the passes that rewrite config/reference.php and config/schema.json on
 * every debug compile (CLI and FrankenPHP workers would otherwise keep invalidating each other's container). The
 * passes are internal: Symfony 8.2 moved them from FrameworkBundle to DependencyInjection and the filter silently
 * stopped matching. This test builds the real debug container and fails when either pass is still registered.
 */
final class KernelConfigDumpPassesTest extends TestCase
{
    // Names as strings: the passes are @internal
    private const string REFERENCE_PASS = 'Symfony\\Component\\DependencyInjection\\Compiler\\PhpConfigReferenceDumpPass';
    private const string SCHEMA_PASS = 'Symfony\\Component\\DependencyInjection\\Compiler\\JsonSchemaConfigDumpPass';

    public function testDebugContainerDoesNotDumpConfigReferenceOrSchema(): void
    {
        self::assertTrue(class_exists(self::REFERENCE_PASS), 'PhpConfigReferenceDumpPass moved - update SymfonyApplicationKernel::build()');
        self::assertTrue(class_exists(self::SCHEMA_PASS), 'JsonSchemaConfigDumpPass moved - update SymfonyApplicationKernel::build()');

        $kernel = new SymfonyApplicationKernel('test', true);
        $container = (function (): ContainerBuilder {
            $this->initializeBundles();

            return $this->buildContainer();
        })->call($kernel);

        $passes = array_map(
            static fn (CompilerPassInterface $pass): string => $pass::class,
            $container->getCompilerPassConfig()->getPasses(),
        );

        self::assertNotContains(self::REFERENCE_PASS, $passes);
        self::assertNotContains(self::SCHEMA_PASS, $passes);
    }
}
