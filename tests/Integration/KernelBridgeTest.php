<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBridgeLogic\Test\Integration;

use Monolog\Handler\TestHandler;
use Msstc4Symfony\LogicBundle\Application\Logging\LoggingMiddleware;
use Msstc4Symfony\LogicBundle\Application\Pipeline\MiddlewareChainInterface;
use Msstc4Symfony\MetricsBridgeLogic\Infrastructure\Metrics\LogicMetric;
use Msstc4Symfony\MetricsBridgeLogic\Infrastructure\Metrics\MetricsMiddleware;
use Msstc4Symfony\SloBridgeLogic\DependencyInjection\CompilerPass\TagActionPointsPass;
use Msstc4Symfony\SloBridgeLogic\Infrastructure\Slo\SloMiddleware;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\BrokenAction;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\BucketAction;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\CheckoutAction;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\EchoAction;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\EchoInput;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\EchoOutput;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\IgnoredAction;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\PaymentAction;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\RecordingMetricRecorder;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\RefundAction;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\RejectedPayment;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\StrictRefundAction;
use Msstc4Symfony\SloBridgeLogic\Test\Integration\Kernel\TestKernel;
use Msstc4Symfony\SloBundle\Domain\Entity\SloDefinition;
use Msstc4Symfony\SloBundle\Domain\Enum\PointType;
use Msstc4Symfony\SloBundle\Domain\Repository\SloCatalogInterface;
use Msstc4Symfony\SloBundle\Domain\ValueObject\PointId;
use Msstc4Symfony\SloBundle\Infrastructure\MetricsBundle\SloMetric;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

#[CoversNothing]
final class KernelBridgeTest extends TestCase
{
    private ?TestKernel $defaultKernel = null;

    #[Override]
    protected function setUp(): void
    {
        (new Filesystem())->remove(TestKernel::cacheRoot());
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->defaultKernel?->shutdown();

        (new Filesystem())->remove(TestKernel::cacheRoot());
    }

    public function testResourceLoadedActionsAreMappedForTheMiddleware(): void
    {
        self::assertSame(
            [
                BrokenAction::class => [BrokenAction::class],
                BucketAction::class => [BucketAction::class],
                CheckoutAction::class => ['checkout'],
                PaymentAction::class => [PaymentAction::class],
                RefundAction::class => [RefundAction::class],
                StrictRefundAction::class => [StrictRefundAction::class],
            ],
            $this->kernel()->getContainer()->getParameter(TagActionPointsPass::SLO_POINTS_PARAMETER),
        );
    }

    public function testTheCatalogHoldsBothSlosOfOneAction(): void
    {
        $catalog = $this->container($this->kernel())->get(SloCatalogInterface::class);
        self::assertInstanceOf(SloCatalogInterface::class, $catalog);

        $names = array_map(
            static fn (SloDefinition $definition): string => $definition->name()->value,
            $catalog->forPoint(PointId::of(PointType::LogicAction, PaymentAction::class)),
        );
        sort($names);

        self::assertSame(['payment.fast', 'payment.run'], $names);
    }

    public function testAnActionTheApplicationTaggedIsMeasuredUnderItsPointId(): void
    {
        $catalog = $this->container($this->kernel())->get(SloCatalogInterface::class);
        self::assertInstanceOf(SloCatalogInterface::class, $catalog);
        self::assertCount(1, $catalog->forPoint(PointId::of(PointType::LogicAction, 'checkout')));
        self::assertSame([], $catalog->forPoint(PointId::of(PointType::LogicAction, CheckoutAction::class)));

        $this->call($this->kernel(), CheckoutAction::class);

        self::assertSame([['checkout.run', 'availability', 'good']], $this->sloEvents());
    }

    public function testTwoSlosOnOneActionAreCountedIndependently(): void
    {
        $this->call($this->kernel(), PaymentAction::class);

        self::assertSame(
            [['payment.fast', 'latency', 'good'], ['payment.run', 'availability', 'good'], ['payment.run', 'latency', 'good']],
            $this->sloEvents(),
        );
    }

    public function testExpectedFailureIsGoodByDefaultAndBadWhenConfigured(): void
    {
        self::assertInstanceOf(RejectedPayment::class, $this->failure(RefundAction::class));
        self::assertSame([['refund.run', 'availability', 'good']], $this->sloEvents());

        $this->recorder()->calls = [];

        self::assertInstanceOf(RejectedPayment::class, $this->failure(StrictRefundAction::class));
        self::assertSame([['refund.strict', 'availability', 'bad']], $this->sloEvents());
    }

    public function testAnErrorIsBadAndRethrownUnchanged(): void
    {
        self::assertSame(BrokenAction::failure(), $this->failure(BrokenAction::class));
        self::assertSame([['broken.run', 'availability', 'bad']], $this->sloEvents());
    }

    public function testActionsWithoutSloAreNotMeasured(): void
    {
        self::assertNotContains(SloMiddleware::class, $this->middlewareClasses(EchoAction::class));

        $classes = $this->middlewareClasses(PaymentAction::class);
        $slo = array_search(SloMiddleware::class, $classes, true);
        self::assertIsInt($slo);
        self::assertSame(LoggingMiddleware::class, $classes[$slo + 1] ?? null);
        if (class_exists(MetricsMiddleware::class)) {
            self::assertSame(MetricsMiddleware::class, $classes[$slo - 1] ?? null);
        }

        $this->call($this->kernel(), EchoAction::class);
        self::assertSame([], $this->sloEvents());
    }

    public function testStrategyAObjectivesWriteNoDedicatedEvents(): void
    {
        $this->assertBucketActionUsesTheHistogram($this->kernel());
    }

    public function testBundleOrderDoesNotChangeTheStrategy(): void
    {
        $kernel = $this->boot(new TestKernel('test', false, metricsBridgeAfterSlo: true));

        try {
            $this->assertBucketActionUsesTheHistogram($kernel);
        } finally {
            $kernel->shutdown();
        }
    }

    public function testUnreachableStorageDoesNotChangeTheActionResult(): void
    {
        $kernel = $this->boot(new TestKernel('test', false, unreachableStorage: true));

        try {
            self::assertSame('paid', $this->call($kernel, PaymentAction::class, new EchoInput('paid'))->text);
            self::assertSame(BrokenAction::failure(), $this->failure(BrokenAction::class, $kernel));

            // Proves the writes really reached the broken storage: metrics-bundle logged each lost one.
            $handler = $this->container($kernel)->get('monolog.handler.main');
            self::assertInstanceOf(TestHandler::class, $handler);
            self::assertTrue($handler->hasErrorThatContains('Cannot save metric "slo_events_total"'));
        } finally {
            $kernel->shutdown();
        }
    }

    public function testCoverageReportsLogicActions(): void
    {
        $tester = new CommandTester((new Application($this->kernel()))->find('slo:coverage'));
        $tester->execute(['--format' => 'json']);

        $report = json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        self::assertIsArray($report['points'] ?? null);
        $points = [];
        foreach ($report['points'] as $point) {
            self::assertIsArray($point);
            if (($point['kind'] ?? null) === 'logic_action' && \is_string($point['point'] ?? null)) {
                $points[$point['point']] = ['status' => $point['status'] ?? null, 'reason' => $point['reason'] ?? null];
            }
        }

        self::assertSame(['status' => 'monitored', 'reason' => null], $points[PaymentAction::class] ?? null);
        self::assertSame('unmonitored', $points[EchoAction::class]['status'] ?? null);
        self::assertSame(['status' => 'ignored', 'reason' => 'internal'], $points[IgnoredAction::class] ?? null);
    }

    private function assertBucketActionUsesTheHistogram(TestKernel $kernel): void
    {
        if (!class_exists(LogicMetric::class)) {
            self::markTestSkipped('msstc4symfony/metrics-bridge-logic is not installed.');
        }

        for ($call = 0; $call < 3; $call++) {
            $this->call($kernel, BucketAction::class);
        }

        $recorder = $this->recorder($kernel);
        self::assertSame([], array_filter($this->sloEvents($kernel), static fn (array $event): bool => $event[0] === 'bucket.run'));
        $observed = array_filter(
            $recorder->calls,
            static fn (array $call): bool => $call['method'] === 'observe' && $call['metric'] === LogicMetric::ACTION_DURATION && ($call['labels'][0] ?? null) === BucketAction::class,
        );
        self::assertCount(3, $observed);
    }

    /**
     * @return list<array{string, string, string}> [slo, objective, result] of every SLO event, sorted
     */
    private function sloEvents(?TestKernel $kernel = null): array
    {
        $events = [];
        foreach ($this->recorder($kernel ?? $this->kernel())->calls as $call) {
            if ($call['method'] !== 'increment' || $call['metric'] !== SloMetric::EVENTS) {
                continue;
            }

            [$slo, $objective, $revision, $result] = $call['labels'] + [null, null, null, null];
            self::assertIsString($slo);
            self::assertIsString($objective);
            self::assertIsString($revision);
            self::assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $revision);
            self::assertIsString($result);
            $events[] = [$slo, $objective, $result];
        }

        sort($events);

        return $events;
    }

    /**
     * @param class-string $action
     */
    private function call(TestKernel $kernel, string $action, EchoInput $input = new EchoInput()): EchoOutput
    {
        $service = $this->container($kernel)->get($action);
        self::assertIsCallable($service);
        $output = $service($input);
        self::assertInstanceOf(EchoOutput::class, $output);

        return $output;
    }

    /**
     * @param class-string $action
     */
    private function failure(string $action, ?TestKernel $kernel = null): Throwable
    {
        $caught = null;

        try {
            $this->call($kernel ?? $this->kernel(), $action);
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        self::assertInstanceOf(Throwable::class, $caught, $action . ' must throw.');

        return $caught;
    }

    /**
     * @param class-string $action
     *
     * @return list<class-string>
     */
    private function middlewareClasses(string $action): array
    {
        $service = $this->container($this->kernel())->get($action);
        self::assertInstanceOf(MiddlewareChainInterface::class, $service);

        return array_map(static fn (object $middleware): string => $middleware::class, $service->middlewares());
    }

    private function recorder(?TestKernel $kernel = null): RecordingMetricRecorder
    {
        $recorder = $this->container($kernel ?? $this->kernel())->get(RecordingMetricRecorder::class);
        self::assertInstanceOf(RecordingMetricRecorder::class, $recorder);

        return $recorder;
    }

    private function container(TestKernel $kernel): ContainerInterface
    {
        $container = $kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);

        return $container;
    }

    private function kernel(): TestKernel
    {
        return $this->defaultKernel ??= $this->boot(new TestKernel('test', false));
    }

    private function boot(TestKernel $kernel): TestKernel
    {
        $kernel->boot();

        return $kernel;
    }
}
