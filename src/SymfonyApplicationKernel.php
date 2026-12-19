<?php

namespace SpeedPuzzling\Web;

use SpeedPuzzling\Web\CompilerPass\RememberMeOnRealTimeInTestsPass;
use SpeedPuzzling\Web\CompilerPass\RememberMeSignatureWithoutPurposePass;
use SpeedPuzzling\Web\CompilerPass\SentryDisableShareHandleCompilerPass;
use SpeedPuzzling\Web\CompilerPass\SessionFreeExceptionListenerPass;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\JsonSchemaConfigDumpPass;
use Symfony\Component\DependencyInjection\Compiler\PhpConfigReferenceDumpPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class SymfonyApplicationKernel extends BaseKernel
{
    use MicroKernelTrait;

    /**
     * In tests a shut-down kernel's container is collected at once, as Symfony's KernelTestCase did itself until 8.1.
     *
     * Symfony 8.2 dropped the gc_collect_cycles() from KernelTestCase::ensureKernelShutdown(). A container is garbage
     * in cycles, and PHP's automatic collector runs by the number of possible cycle roots, not by bytes: a few large
     * graphs never trigger it. With the cache cold - every CI run starts with an empty var/cache - each kernel a test
     * boots left ~24 MB behind, and the ParaTest workers hit their 512 MB (PuzzledGateTest,
     * FeatureRequestEmailTemplatesTest, CompeteTextsTest - which boots a kernel per render, 2026-12-19). Here, not after
     * each test: one test may boot many kernels. Never in production, where a worker shuts down only to exit.
     */
    public function shutdown(): void
    {
        parent::shutdown();

        if ($this->environment === 'test') {
            gc_collect_cycles();
        }
    }

    protected function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new SentryDisableShareHandleCompilerPass());
        $container->addCompilerPass(new SessionFreeExceptionListenerPass());
        $container->addCompilerPass(new RememberMeSignatureWithoutPurposePass());

        if ($this->environment === 'test') {
            $container->addCompilerPass(new RememberMeOnRealTimeInTestsPass());
        }

        // The PhpConfigReferenceDumpPass (and since Symfony 8.2 its JsonSchemaConfigDumpPass twin for
        // config/schema.json, both in the DependencyInjection component) regenerates config/reference.php on
        // every debug container compile and registers it as a tracked container resource.
        // Its content is runtime-dependent: mercure-bundle's config tree branches on
        // function_exists('mercure_publish'), which exists in the FrankenPHP workers but
        // not in CLI PHP. CLI compiles (phpunit, bin/console) and worker compiles
        // (web/web-test) therefore keep rewriting the file with two alternating variants,
        // each rewrite invalidating the other runtime's compiled container - an endless
        // recompile ping-pong that also OOMs the Panther suite when recompiles land
        // mid-run. Drop both passes: config/reference.php and config/schema.json stay as committed;
        // to regenerate them deliberately (e.g. after a Symfony upgrade), temporarily comment this out
        // and run bin/console cache:warmup. KernelConfigDumpPassesTest fails when a Symfony release
        // moves the passes again (8.2 did - the filter silently stopped working).
        $passConfig = $container->getCompilerPassConfig();
        $passConfig->setBeforeOptimizationPasses(array_values(array_filter(
            $passConfig->getBeforeOptimizationPasses(),
            // @phpstan-ignore instanceof.internalClass, instanceof.internalClass (the passes have no public off-switch)
            static fn (CompilerPassInterface $pass): bool => !$pass instanceof PhpConfigReferenceDumpPass && !$pass instanceof JsonSchemaConfigDumpPass,
        )));
    }
}
