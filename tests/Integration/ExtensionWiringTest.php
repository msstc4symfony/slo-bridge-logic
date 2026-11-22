<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBridgeLogic\Test\Integration;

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
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Executes src/Resources/config/services.php, which strict coverage metadata cannot attribute to a class.
 */
#[CoversNothing]
final class ExtensionWiringTest extends TestCase
{
    public function testTheExtensionRegistersOnlyTheMiddleware(): void
    {
        $extension = (new SloBridgeLogicBundle())->getContainerExtension();
        self::assertNotNull($extension);
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());

        $extension->load([], $container);

        self::assertSame(['service_container', SloMiddleware::class], array_keys($container->getDefinitions()));
        self::assertSame([], $container->getParameter(TagActionPointsPass::SLO_POINTS_PARAMETER));
        self::assertSame([['channel' => 'slo_bundle']], $container->getDefinition(SloMiddleware::class)->getTag('monolog.logger'));
        self::assertSame([['method' => 'reset']], $container->getDefinition(SloMiddleware::class)->getTag('kernel.reset'));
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
}
