<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBridgeLogic\Test\Unit;

use Closure;
use Msstc4Symfony\SloBridgeLogic\DependencyInjection\CompilerPass\TagActionPointsPass;
use Msstc4Symfony\SloBridgeLogic\SloBridgeLogicBundle;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;

#[CoversClass(SloBridgeLogicBundle::class)]
final class SloBridgeLogicBundleTest extends TestCase
{
    public function testBuildRegistersThePassAtPriority10(): void
    {
        $container = new ContainerBuilder();
        $above = $this->probe();
        $below = $this->probe();
        $container->addCompilerPass($above, PassConfig::TYPE_BEFORE_OPTIMIZATION, 11);
        $container->addCompilerPass($below, PassConfig::TYPE_BEFORE_OPTIMIZATION, 9);

        (new SloBridgeLogicBundle())->build($container);

        $passes = array_values($container->getCompilerPassConfig()->getBeforeOptimizationPasses());
        $ours = $this->position($passes, static fn (CompilerPassInterface $pass): bool => $pass instanceof TagActionPointsPass);

        self::assertSame(10, TagActionPointsPass::PRIORITY);
        self::assertIsInt($ours);
        self::assertSame($ours - 1, $this->position($passes, static fn (CompilerPassInterface $pass): bool => $pass === $above));
        self::assertSame($ours + 1, $this->position($passes, static fn (CompilerPassInterface $pass): bool => $pass === $below));
    }

    public function testExtensionAliasFollowsTheFamilyNaming(): void
    {
        $extension = (new SloBridgeLogicBundle())->getContainerExtension();
        self::assertNotNull($extension);
        self::assertSame('msstc4symfony_slo_bridge_logic', $extension->getAlias());

        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());

        $extension->load([], $container);

        self::assertSame(['service_container'], array_keys($container->getDefinitions()));
    }

    /**
     * @param list<CompilerPassInterface> $passes
     * @param Closure(CompilerPassInterface): bool $matches
     */
    private function position(array $passes, Closure $matches): int|false
    {
        foreach ($passes as $index => $pass) {
            if ($matches($pass)) {
                return $index;
            }
        }

        return false;
    }

    private function probe(): CompilerPassInterface
    {
        return new class implements CompilerPassInterface {
            #[Override]
            public function process(ContainerBuilder $container): void
            {
            }
        };
    }
}
