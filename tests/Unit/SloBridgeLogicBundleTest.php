<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBridgeLogic\Test\Unit;

use Closure;
use Msstc4Symfony\LogicBundle\Application\Action\ActionNameResolver;
use Msstc4Symfony\LogicBundle\Application\Action\InputInterface;
use Msstc4Symfony\LogicBundle\Application\Action\OutputInterface;
use Msstc4Symfony\LogicBundle\Application\Pipeline\ActionContext;
use Msstc4Symfony\SloBridgeLogic\DependencyInjection\CompilerPass\TagActionPointsPass;
use Msstc4Symfony\SloBridgeLogic\Infrastructure\Slo\SloMiddleware;
use Msstc4Symfony\SloBridgeLogic\SloBridgeLogicBundle;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\EchoInput;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\EchoOutput;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\PaymentAction;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\RecordingEventRecorder;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\RecordingLogger;
use Msstc4Symfony\SloBundle\Application\Port\EventRecorderInterface;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;

#[CoversClass(SloBridgeLogicBundle::class)]
#[UsesClass(SloMiddleware::class)]
#[UsesClass(TagActionPointsPass::class)]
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

        self::assertSame(['service_container', SloMiddleware::class], array_keys($container->getDefinitions()));
        self::assertSame([], $container->getParameter(TagActionPointsPass::SLO_ACTIONS_PARAMETER));
        self::assertSame([['channel' => 'slo_bundle']], $container->getDefinition(SloMiddleware::class)->getTag('monolog.logger'));
    }

    public function testTheMiddlewareWorksWithoutALoggerService(): void
    {
        $recorder = new RecordingEventRecorder();
        $container = $this->container();
        $container->compile(true);
        $container->set(EventRecorderInterface::class, $recorder);

        $middleware = $container->get(SloMiddleware::class);
        self::assertInstanceOf(SloMiddleware::class, $middleware);
        self::assertTrue($middleware->supports(new ActionContext(PaymentAction::class)));

        $output = new EchoOutput('ok');
        self::assertSame($output, $middleware->handle(new EchoInput(), new ActionContext(PaymentAction::class), static fn (InputInterface $input): OutputInterface => $output));
        self::assertCount(1, $recorder->inputs);
    }

    public function testTheMiddlewareGetsTheLoggerService(): void
    {
        $logger = new RecordingLogger();
        $recorder = new RecordingEventRecorder(new RuntimeException('storage down'));
        $container = $this->container();
        $container->register('logger')->setSynthetic(true)->setPublic(true);
        $container->setAlias(LoggerInterface::class, 'logger');
        $container->compile(true);
        $container->set('logger', $logger);
        $container->set(EventRecorderInterface::class, $recorder);

        $middleware = $container->get(SloMiddleware::class);
        self::assertInstanceOf(SloMiddleware::class, $middleware);
        $middleware->handle(new EchoInput(), new ActionContext(PaymentAction::class), static fn (InputInterface $input): OutputInterface => new EchoOutput('ok'));

        self::assertCount(1, $logger->records);
    }

    private function container(): ContainerBuilder
    {
        $bundle = new SloBridgeLogicBundle();
        $extension = $bundle->getContainerExtension();
        self::assertNotNull($extension);

        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $container->register(EventRecorderInterface::class)->setSynthetic(true)->setPublic(true);
        $container->register(ActionNameResolver::class);
        $container->register('app.payment', PaymentAction::class)->addTag(TagActionPointsPass::LOGIC_ACTION_TAG);
        $extension->load([], $container);
        $bundle->build($container);
        $container->getDefinition(SloMiddleware::class)->setPublic(true);

        return $container;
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
