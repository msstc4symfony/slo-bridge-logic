<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBridgeLogic\Test\Unit;

use LogicException;
use Msstc4Symfony\LogicBundle\Application\Action\ActionNameResolver;
use Msstc4Symfony\LogicBundle\Application\Logging\Builder\ActionNameBuilderInterface;
use Msstc4Symfony\LogicBundle\DependencyInjection\CompilerPass\WrapActionsPass;
use Msstc4Symfony\SloBridgeLogic\DependencyInjection\CompilerPass\TagActionPointsPass;
use Msstc4Symfony\SloBridgeLogic\Infrastructure\Slo\SloMiddleware;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\AbstractAction;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\BucketAction;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\EchoAction;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\IgnoredAction;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\NotAnAction;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\PaymentAction;
use Msstc4Symfony\SloBundle\Application\Discovery\PointTag;
use Msstc4Symfony\SloBundle\Application\Port\EventRecorderInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

#[CoversClass(TagActionPointsPass::class)]
final class TagActionPointsPassTest extends TestCase
{
    public function testTagsEveryActionAsALogicActionPoint(): void
    {
        $container = $this->container();
        $this->action($container, 'echo', EchoAction::class);
        $this->action($container, 'ignored', IgnoredAction::class);

        (new TagActionPointsPass())->process($container);

        self::assertSame(
            [['type' => 'logic_action', 'id' => EchoAction::class, 'metric_label' => EchoAction::class]],
            $container->getDefinition('echo')->getTag(PointTag::TAG),
        );
        self::assertSame(
            [['type' => 'logic_action', 'id' => IgnoredAction::class, 'metric_label' => IgnoredAction::class]],
            $container->getDefinition('ignored')->getTag(PointTag::TAG),
        );
    }

    public function testResolvesTheClassThroughTheParameterBag(): void
    {
        $container = $this->container();
        $container->setParameter('app.echo_class', EchoAction::class);
        $container->register('echo', '%app.echo_class%')->addTag(TagActionPointsPass::LOGIC_ACTION_TAG);
        $container->register(PaymentAction::class)->addTag(TagActionPointsPass::LOGIC_ACTION_TAG);

        (new TagActionPointsPass())->process($container);

        self::assertSame(
            [['type' => 'logic_action', 'id' => EchoAction::class, 'metric_label' => EchoAction::class]],
            $container->getDefinition('echo')->getTag(PointTag::TAG),
        );
        self::assertSame(
            [['type' => 'logic_action', 'id' => PaymentAction::class, 'metric_label' => PaymentAction::class]],
            $container->getDefinition(PaymentAction::class)->getTag(PointTag::TAG),
        );
    }

    public function testOmitsTheMetricLabelWhenAnActionNameBuilderExists(): void
    {
        $container = $this->container();
        $this->action($container, 'echo', EchoAction::class);
        $container->register('app.name_builder', ActionNameBuilderInterface::class)->addTag(ActionNameBuilderInterface::class);

        (new TagActionPointsPass())->process($container);

        self::assertSame(
            [['type' => 'logic_action', 'id' => EchoAction::class]],
            $container->getDefinition('echo')->getTag(PointTag::TAG),
        );
    }

    public function testKeepsTheMetricLabelWhenTheOnlyActionNameBuilderIsAbstract(): void
    {
        $container = $this->container();
        $this->action($container, 'echo', EchoAction::class);
        $container->register('app.name_builder', ActionNameBuilderInterface::class)
            ->addTag(ActionNameBuilderInterface::class)
            ->setAbstract(true)
        ;

        (new TagActionPointsPass())->process($container);

        self::assertSame(
            [['type' => 'logic_action', 'id' => EchoAction::class, 'metric_label' => EchoAction::class]],
            $container->getDefinition('echo')->getTag(PointTag::TAG),
        );
    }

    public function testTheActionTagMatchesLogicBundle(): void
    {
        self::assertSame(WrapActionsPass::ACTION_TAG, TagActionPointsPass::LOGIC_ACTION_TAG);
    }

    public function testListsOnlyActionsDeclaringSlo(): void
    {
        $container = $this->container();
        $this->action($container, 'payment', PaymentAction::class);
        $this->action($container, 'echo', EchoAction::class);
        $this->action($container, 'ignored', IgnoredAction::class);

        (new TagActionPointsPass())->process($container);

        self::assertSame([PaymentAction::class => [PaymentAction::class]], $container->getParameter(TagActionPointsPass::SLO_POINTS_PARAMETER));
        self::assertTrue($container->hasDefinition(SloMiddleware::class));
    }

    public function testListsNothingAndDropsTheMiddlewareWhenNoActionDeclaresSlo(): void
    {
        $container = $this->container();
        $this->action($container, 'echo', EchoAction::class);

        (new TagActionPointsPass())->process($container);

        self::assertSame([], $container->getParameter(TagActionPointsPass::SLO_POINTS_PARAMETER));
        self::assertFalse($container->hasDefinition(SloMiddleware::class));
    }

    public function testSortsTheListedActions(): void
    {
        $container = $this->container();
        $this->action($container, 'a.payment', PaymentAction::class);
        $this->action($container, 'b.bucket', BucketAction::class);

        (new TagActionPointsPass())->process($container);

        self::assertSame([BucketAction::class => [BucketAction::class], PaymentAction::class => [PaymentAction::class]], $container->getParameter(TagActionPointsPass::SLO_POINTS_PARAMETER));
    }

    public function testSkipsAbstractDecoratedAndNonActionServices(): void
    {
        $container = $this->container();
        $this->action($container, 'abstract', AbstractAction::class)->setAbstract(true);
        $this->action($container, 'echo', EchoAction::class);
        $this->action($container, 'echo.decorator', PaymentAction::class)->setDecoratedService('echo');
        $this->action($container, 'not_an_action', NotAnAction::class);
        $this->action($container, 'missing', 'App\Missing\Action');
        $this->action($container, 'z.payment', PaymentAction::class);

        (new TagActionPointsPass())->process($container);

        foreach (['abstract', 'echo.decorator', 'not_an_action', 'missing'] as $id) {
            self::assertFalse($container->getDefinition($id)->hasTag(PointTag::TAG), $id);
        }

        // Skipped services sort before both Actions: skipping one must not end the scan.
        self::assertTrue($container->getDefinition('echo')->hasTag(PointTag::TAG));
        self::assertTrue($container->getDefinition('z.payment')->hasTag(PointTag::TAG));
        self::assertSame([PaymentAction::class => [PaymentAction::class]], $container->getParameter(TagActionPointsPass::SLO_POINTS_PARAMETER));
    }

    public function testTagsAClassServedByTwoServicesOnce(): void
    {
        $container = $this->container();
        $this->action($container, 'b.payment', PaymentAction::class);
        $this->action($container, 'a.payment', PaymentAction::class);

        (new TagActionPointsPass())->process($container);

        self::assertTrue($container->getDefinition('a.payment')->hasTag(PointTag::TAG));
        self::assertFalse($container->getDefinition('b.payment')->hasTag(PointTag::TAG));
        self::assertSame([PaymentAction::class => [PaymentAction::class]], $container->getParameter(TagActionPointsPass::SLO_POINTS_PARAMETER));
    }

    public function testLeavesAnAlreadyTaggedServiceAlone(): void
    {
        $container = $this->container();
        $point = ['type' => 'logic_action', 'id' => 'app.payment'];
        $this->action($container, 'z.payment', PaymentAction::class)->addTag(PointTag::TAG, $point);
        $this->action($container, 'a.payment', PaymentAction::class);
        $this->action($container, 'b.echo', EchoAction::class);

        (new TagActionPointsPass())->process($container);

        self::assertSame([$point], $container->getDefinition('z.payment')->getTag(PointTag::TAG));
        self::assertFalse($container->getDefinition('a.payment')->hasTag(PointTag::TAG));
        self::assertTrue($container->getDefinition('b.echo')->hasTag(PointTag::TAG));
        self::assertSame([PaymentAction::class => ['app.payment']], $container->getParameter(TagActionPointsPass::SLO_POINTS_PARAMETER));
    }

    public function testMapsEveryLogicActionIdTheApplicationTagged(): void
    {
        $container = $this->container();
        $this->action($container, 'a.payment', PaymentAction::class)->addTag(PointTag::TAG, ['type' => 'logic_action', 'id' => 'pay']);
        $this->action($container, 'b.payment', PaymentAction::class)->addTag(PointTag::TAG, ['type' => 'logic_action', 'id' => 'checkout']);

        (new TagActionPointsPass())->process($container);

        self::assertSame([PaymentAction::class => ['checkout', 'pay']], $container->getParameter(TagActionPointsPass::SLO_POINTS_PARAMETER));
    }

    public function testAnActionTaggedOnlyWithAnotherPointTypeIsNotMeasured(): void
    {
        $container = $this->container();
        $this->action($container, 'payment', PaymentAction::class)->addTag(PointTag::TAG, ['type' => 'operation', 'id' => 'payment']);
        $this->action($container, 'blank', BucketAction::class)->addTag(PointTag::TAG, ['type' => 'logic_action', 'id' => '']);

        (new TagActionPointsPass())->process($container);

        self::assertSame([['type' => 'operation', 'id' => 'payment']], $container->getDefinition('payment')->getTag(PointTag::TAG));
        self::assertSame([], $container->getParameter(TagActionPointsPass::SLO_POINTS_PARAMETER));
        self::assertFalse($container->hasDefinition(SloMiddleware::class));
    }

    public function testFailsWithoutSloBundle(): void
    {
        $container = new ContainerBuilder();
        $container->register(ActionNameResolver::class);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('SloBridgeLogicBundle needs SloBundle: register Msstc4Symfony\SloBundle\SloBundle in config/bundles.php.');

        (new TagActionPointsPass())->process($container);
    }

    public function testFailsWithoutLogicBundle(): void
    {
        $container = new ContainerBuilder();
        $container->register(EventRecorderInterface::class);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('SloBridgeLogicBundle needs LogicBundle: register Msstc4Symfony\LogicBundle\LogicBundle in config/bundles.php.');

        (new TagActionPointsPass())->process($container);
    }

    public function testAcceptsTheEventRecorderAsAnAlias(): void
    {
        $container = new ContainerBuilder();
        $container->register('slo.recorder');
        $container->setAlias(EventRecorderInterface::class, 'slo.recorder');
        $container->register(ActionNameResolver::class);

        (new TagActionPointsPass())->process($container);

        self::assertSame([], $container->getParameter(TagActionPointsPass::SLO_POINTS_PARAMETER));
    }

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register(EventRecorderInterface::class);
        $container->register(ActionNameResolver::class);
        $container->register(SloMiddleware::class);

        return $container;
    }

    private function action(ContainerBuilder $container, string $id, string $class): Definition
    {
        return $container->register($id, $class)->addTag(TagActionPointsPass::LOGIC_ACTION_TAG);
    }
}
