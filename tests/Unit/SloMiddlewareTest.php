<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBridgeLogic\Test\Unit;

use Closure;
use Msstc4Symfony\LogicBundle\Application\Action\InputInterface;
use Msstc4Symfony\LogicBundle\Application\Action\OutputInterface;
use Msstc4Symfony\LogicBundle\Application\Pipeline\ActionContext;
use Msstc4Symfony\LogicBundle\Application\Pipeline\Attribute\AsActionMiddleware;
use Msstc4Symfony\SloBridgeLogic\Infrastructure\Slo\SloMiddleware;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\EchoAction;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\EchoInput;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\EchoOutput;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\PaymentAction;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\RecordingEventRecorder;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\RecordingLogger;
use Msstc4Symfony\SloBridgeLogic\Test\Fixtures\RejectedPayment;
use Msstc4Symfony\SloBundle\Application\Evaluation\RecordEvent\Input;
use Msstc4Symfony\SloBundle\Domain\Enum\Outcome;
use Msstc4Symfony\SloBundle\Domain\Enum\PointType;
use Msstc4Symfony\SloBundle\Domain\ValueObject\PointId;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Throwable;

#[CoversClass(SloMiddleware::class)]
final class SloMiddlewareTest extends TestCase
{
    private RecordingEventRecorder $recorder;

    #[Override]
    protected function setUp(): void
    {
        $this->recorder = new RecordingEventRecorder();
    }

    public function testSupportsOnlyActionsDeclaringSlo(): void
    {
        $middleware = $this->middleware();

        self::assertTrue($middleware->supports(new ActionContext(PaymentAction::class)));
        self::assertFalse($middleware->supports(new ActionContext(EchoAction::class)));
    }

    public function testRecordsASuccessAndReturnsTheSameOutput(): void
    {
        $output = new EchoOutput('ok');

        $result = $this->handle($this->middleware(), static fn (InputInterface $input): OutputInterface => $output);

        self::assertSame($output, $result);
        $input = $this->singleInput();
        self::assertTrue($input->point->equals(PointId::of(PointType::LogicAction, PaymentAction::class)));
        self::assertSame(PointType::LogicAction, $input->observation->pointType);
        self::assertSame(Outcome::Success, $input->observation->outcome);
        self::assertGreaterThanOrEqual(0.0, $input->observation->durationSeconds);
        // Far above any real run, far below a duration computed from the raw monotonic clock.
        self::assertLessThan(60.0, $input->observation->durationSeconds);
    }

    public function testRecordsAnErrorAndRethrowsTheSameException(): void
    {
        $this->assertRethrows(new RuntimeException('boom'), $this->middleware());

        self::assertSame(Outcome::Error, $this->singleInput()->observation->outcome);
    }

    public function testRecordsAnExpectedFailureAndRethrowsIt(): void
    {
        $this->assertRethrows(new RejectedPayment('card declined'), $this->middleware());

        self::assertSame(Outcome::ExpectedFailure, $this->singleInput()->observation->outcome);
    }

    public function testValidationFailedExceptionIsAnExpectedFailure(): void
    {
        if (!class_exists(ValidationFailedException::class)) {
            self::markTestSkipped('symfony/validator is not installed.');
        }

        $this->assertRethrows(new ValidationFailedException('value', new ConstraintViolationList()), $this->middleware());

        self::assertSame(Outcome::ExpectedFailure, $this->singleInput()->observation->outcome);
    }

    public function testRecordsOncePerCall(): void
    {
        $middleware = $this->middleware();

        $this->handle($middleware, static fn (InputInterface $input): OutputInterface => new EchoOutput('one'));
        $this->handle($middleware, static fn (InputInterface $input): OutputInterface => new EchoOutput('two'));

        self::assertCount(2, $this->recorder->inputs);
    }

    public function testARecorderFailureDoesNotFailTheAction(): void
    {
        $logger = new RecordingLogger();
        $failure = new RuntimeException('storage down');
        $middleware = new SloMiddleware(new RecordingEventRecorder($failure), $logger, [PaymentAction::class]);
        $output = new EchoOutput('ok');

        self::assertSame($output, $this->handle($middleware, static fn (InputInterface $input): OutputInterface => $output));
        self::assertCount(1, $logger->records);
        self::assertSame(LogLevel::WARNING, $logger->records[0]['level']);
        self::assertSame('SLO event of a logic action was not recorded.', $logger->records[0]['message']);
        self::assertSame(PaymentAction::class, $logger->records[0]['context']['action'] ?? null);
        self::assertSame($failure, $logger->records[0]['context']['exception'] ?? null);
    }

    public function testARecorderFailureKeepsTheActionException(): void
    {
        $logger = new RecordingLogger();
        $middleware = new SloMiddleware(new RecordingEventRecorder(new RuntimeException('storage down')), $logger, [PaymentAction::class]);

        $this->assertRethrows(new RuntimeException('boom'), $middleware);

        self::assertCount(1, $logger->records);
        self::assertSame(LogLevel::WARNING, $logger->records[0]['level']);
    }

    public function testAFailingLoggerIsSwallowed(): void
    {
        $middleware = new SloMiddleware(
            new RecordingEventRecorder(new RuntimeException('storage down')),
            new RecordingLogger(new RuntimeException('logger down')),
            [PaymentAction::class],
        );
        $output = new EchoOutput('ok');

        self::assertSame($output, $this->handle($middleware, static fn (InputInterface $input): OutputInterface => $output));
    }

    public function testAFailingLoggerKeepsTheActionException(): void
    {
        $middleware = new SloMiddleware(
            new RecordingEventRecorder(new RuntimeException('storage down')),
            new RecordingLogger(new RuntimeException('logger down')),
            [PaymentAction::class],
        );

        $this->assertRethrows(new RuntimeException('boom'), $middleware);
    }

    public function testPriorityIs350(): void
    {
        $attributes = (new ReflectionClass(SloMiddleware::class))->getAttributes(AsActionMiddleware::class);

        self::assertCount(1, $attributes);
        self::assertSame(350, SloMiddleware::PRIORITY);
        self::assertSame(SloMiddleware::PRIORITY, $attributes[0]->newInstance()->priority);
    }

    private function middleware(): SloMiddleware
    {
        return new SloMiddleware($this->recorder, new RecordingLogger(), [PaymentAction::class]);
    }

    /**
     * @param Closure(InputInterface): OutputInterface $next
     */
    private function handle(SloMiddleware $middleware, Closure $next): OutputInterface
    {
        return $middleware->handle(new EchoInput(), new ActionContext(PaymentAction::class), $next);
    }

    private function assertRethrows(Throwable $failure, SloMiddleware $middleware): void
    {
        $caught = null;

        try {
            $this->handle($middleware, static fn (InputInterface $input): never => throw $failure);
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        self::assertSame($failure, $caught, 'The same exception instance must be rethrown.');
    }

    private function singleInput(): Input
    {
        self::assertCount(1, $this->recorder->inputs);

        return $this->recorder->inputs[0];
    }
}
