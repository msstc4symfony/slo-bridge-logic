<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBridgeLogic\Test\Unit;

use Closure;
use LogicException;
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
use Msstc4Symfony\SloBundle\Application\Port\EventRecorderInterface;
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
    private const POINTS = [PaymentAction::class => [PaymentAction::class]];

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
    }

    public function testMeasuresTheDurationOnTheInjectedClock(): void
    {
        $ticks = [5_000_000_000, 5_250_000_000];
        $clock = static function () use (&$ticks): int {
            $tick = array_shift($ticks);
            self::assertIsInt($tick);

            return $tick;
        };
        $middleware = new SloMiddleware($this->recorder, new RecordingLogger(), self::POINTS, $clock);

        $this->handle($middleware, static fn (InputInterface $input): OutputInterface => new EchoOutput('ok'));

        self::assertSame(0.25, $this->singleInput()->observation->durationSeconds);
    }

    public function testRecordsOnEveryPointIdOfTheAction(): void
    {
        $middleware = new SloMiddleware($this->recorder, new RecordingLogger(), [PaymentAction::class => ['checkout', PaymentAction::class]]);

        $this->handle($middleware, static fn (InputInterface $input): OutputInterface => new EchoOutput('ok'));

        self::assertSame(
            ['logic_action:checkout', 'logic_action:' . PaymentAction::class],
            array_map(static fn (Input $input): string => $input->point->toString(), $this->recorder->inputs),
        );
    }

    public function testAFailureOnOnePointStillRecordsTheOthers(): void
    {
        $logger = new RecordingLogger();
        $recorder = new class implements EventRecorderInterface {
            /** @var list<Input> */
            public array $inputs = [];

            #[Override]
            public function record(Input $input): void
            {
                if ($input->point->id === 'checkout') {
                    throw new RuntimeException('storage down');
                }

                $this->inputs[] = $input;
            }
        };
        $middleware = new SloMiddleware($recorder, $logger, [PaymentAction::class => ['checkout', PaymentAction::class]]);

        $this->handle($middleware, static fn (InputInterface $input): OutputInterface => new EchoOutput('ok'));

        self::assertCount(1, $recorder->inputs);
        self::assertSame('logic_action:' . PaymentAction::class, $recorder->inputs[0]->point->toString());
        self::assertSame('logic_action:checkout', $logger->records[0]['context']['point'] ?? null);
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
        $middleware = new SloMiddleware(new RecordingEventRecorder($failure), $logger, self::POINTS);
        $output = new EchoOutput('ok');

        self::assertSame($output, $this->handle($middleware, static fn (InputInterface $input): OutputInterface => $output));
        self::assertCount(1, $logger->records);
        self::assertSame(LogLevel::WARNING, $logger->records[0]['level']);
        self::assertSame('SLO event of a logic action was not recorded.', $logger->records[0]['message']);
        self::assertSame(PaymentAction::class, $logger->records[0]['context']['action'] ?? null);
        self::assertSame('logic_action:' . PaymentAction::class, $logger->records[0]['context']['point'] ?? null);
        self::assertSame($failure, $logger->records[0]['context']['exception'] ?? null);
    }

    public function testARecorderFailureKeepsTheActionException(): void
    {
        $logger = new RecordingLogger();
        $middleware = new SloMiddleware(new RecordingEventRecorder(new RuntimeException('storage down')), $logger, self::POINTS);

        $this->assertRethrows(new RuntimeException('boom'), $middleware);

        self::assertCount(1, $logger->records);
        self::assertSame(LogLevel::WARNING, $logger->records[0]['level']);
    }

    public function testAFailingLoggerIsSwallowed(): void
    {
        $middleware = new SloMiddleware(
            new RecordingEventRecorder(new RuntimeException('storage down')),
            new RecordingLogger(new RuntimeException('logger down')),
            self::POINTS,
        );
        $output = new EchoOutput('ok');

        self::assertSame($output, $this->handle($middleware, static fn (InputInterface $input): OutputInterface => $output));
    }

    public function testAFailingLoggerKeepsTheActionException(): void
    {
        $middleware = new SloMiddleware(
            new RecordingEventRecorder(new RuntimeException('storage down')),
            new RecordingLogger(new RuntimeException('logger down')),
            self::POINTS,
        );

        $this->assertRethrows(new RuntimeException('boom'), $middleware);
    }

    public function testWarnsOncePerActionAndExceptionClassUntilReset(): void
    {
        $logger = new RecordingLogger();
        $points = [PaymentAction::class => [PaymentAction::class], EchoAction::class => [EchoAction::class]];
        $middleware = new SloMiddleware(new RecordingEventRecorder(new RuntimeException('storage down')), $logger, $points);
        $ok = static fn (InputInterface $input): OutputInterface => new EchoOutput('ok');

        $this->handle($middleware, $ok);
        $this->handle($middleware, $ok);
        self::assertCount(1, $logger->records);

        $middleware->handle(new EchoInput(), new ActionContext(EchoAction::class), $ok);
        self::assertCount(2, $logger->records);

        $middleware->reset();
        $this->handle($middleware, $ok);
        self::assertCount(3, $logger->records);
    }

    public function testWarnsAgainForAnotherExceptionClass(): void
    {
        $logger = new RecordingLogger();
        $ok = static fn (InputInterface $input): OutputInterface => new EchoOutput('ok');

        $failures = [new RuntimeException('down'), new LogicException('broken'), new RuntimeException('still down')];
        $recorder = new class($failures) implements EventRecorderInterface {
            /** @param list<Throwable> $failures */
            public function __construct(private array $failures)
            {
            }

            #[Override]
            public function record(Input $input): void
            {
                throw array_shift($this->failures) ?? new RuntimeException('exhausted');
            }
        };
        $middleware = new SloMiddleware($recorder, $logger, self::POINTS);

        $this->handle($middleware, $ok);
        $this->handle($middleware, $ok);
        $this->handle($middleware, $ok);

        self::assertSame(['down', 'broken'], $this->loggedExceptionMessages($logger));
    }

    public function testAClockFailingAtTheStartRecordsNothingAndKeepsTheOutput(): void
    {
        $logger = new RecordingLogger();
        $failure = new RuntimeException('no clock');
        $clock = static fn (): int => throw $failure;
        $middleware = new SloMiddleware($this->recorder, $logger, self::POINTS, $clock);
        $output = new EchoOutput('ok');

        self::assertSame($output, $this->handle($middleware, static fn (InputInterface $input): OutputInterface => $output));
        self::assertSame([], $this->recorder->inputs);
        self::assertCount(1, $logger->records);
        self::assertSame($failure, $logger->records[0]['context']['exception'] ?? null);
        self::assertSame('logic_action:' . PaymentAction::class, $logger->records[0]['context']['point'] ?? null);
    }

    public function testAClockFailingAtTheEndRecordsNothingAndKeepsTheException(): void
    {
        $logger = new RecordingLogger();
        $calls = 0;
        $clock = static function () use (&$calls): int {
            if (++$calls > 1) {
                throw new RuntimeException('clock lost');
            }

            return 1;
        };
        $points = [PaymentAction::class => ['checkout', PaymentAction::class]];
        $middleware = new SloMiddleware($this->recorder, $logger, $points, $clock);

        $this->assertRethrows(new RuntimeException('boom'), $middleware);

        self::assertSame([], $this->recorder->inputs);
        self::assertSame(['clock lost'], $this->loggedExceptionMessages($logger));
        self::assertSame(
            'logic_action:checkout, logic_action:' . PaymentAction::class,
            $logger->records[0]['context']['point'] ?? null,
        );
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
        return new SloMiddleware($this->recorder, new RecordingLogger(), self::POINTS);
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

    /**
     * @return list<string>
     */
    private function loggedExceptionMessages(RecordingLogger $logger): array
    {
        $messages = [];
        foreach ($logger->records as $record) {
            $exception = $record['context']['exception'] ?? null;
            self::assertInstanceOf(Throwable::class, $exception);
            $messages[] = $exception->getMessage();
        }

        return $messages;
    }

    private function singleInput(): Input
    {
        self::assertCount(1, $this->recorder->inputs);

        return $this->recorder->inputs[0];
    }
}
