<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBridgeLogic\Infrastructure\Slo;

use Closure;
use Msstc4Symfony\LogicBundle\Application\Action\ActionInterface;
use Msstc4Symfony\LogicBundle\Application\Action\ActionOutcome;
use Msstc4Symfony\LogicBundle\Application\Action\InputInterface;
use Msstc4Symfony\LogicBundle\Application\Action\OutputInterface;
use Msstc4Symfony\LogicBundle\Application\Pipeline\ActionContext;
use Msstc4Symfony\LogicBundle\Application\Pipeline\ActionMiddlewareInterface;
use Msstc4Symfony\LogicBundle\Application\Pipeline\Attribute\AsActionMiddleware;
use Msstc4Symfony\SloBundle\Application\Evaluation\RecordEvent\Input;
use Msstc4Symfony\SloBundle\Application\Port\EventRecorderInterface;
use Msstc4Symfony\SloBundle\Domain\Enum\Outcome;
use Msstc4Symfony\SloBundle\Domain\Enum\PointType;
use Msstc4Symfony\SloBundle\Domain\ValueObject\Observation;
use Msstc4Symfony\SloBundle\Domain\ValueObject\PointId;
use Override;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * Records one observation per call and point id; fanning it out to every #[Slo] of the point is slo-bundle's job.
 *
 * @internal
 */
#[AsActionMiddleware(priority: self::PRIORITY)]
final class SloMiddleware implements ActionMiddlewareInterface, ResetInterface
{
    public const PRIORITY = 350;

    /** @var Closure(): (int|float) monotonic nanoseconds */
    private readonly Closure $clock;

    /** @var array<string, array<class-string<Throwable>, class-string<Throwable>>> Action class => exception classes warned about since the last reset */
    private array $warned = [];

    /**
     * @param array<class-string<ActionInterface<OutputInterface>>, non-empty-list<non-empty-string>> $sloPoints Actions declaring #[Slo] => their logic_action point ids
     * @param (Closure(): (int|float))|null $clock monotonic nanoseconds, hrtime(true) by default
     */
    public function __construct(
        private readonly EventRecorderInterface $recorder,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly array $sloPoints = [],
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int|float => hrtime(true);
    }

    #[Override]
    public function supports(ActionContext $context): bool
    {
        return isset($this->sloPoints[$context->actionClass]);
    }

    #[Override]
    public function handle(InputInterface $input, ActionContext $context, Closure $next): OutputInterface
    {
        $start = ($this->clock)();
        $failure = null;

        try {
            return $next($input);
        } catch (Throwable $exception) {
            $failure = $exception;

            throw $exception;
        } finally {
            $this->record($context, $failure, $start);
        }
    }

    #[Override]
    public function reset(): void
    {
        $this->warned = [];
    }

    private function record(ActionContext $context, ?Throwable $failure, int|float $start): void
    {
        $seconds = (($this->clock)() - $start) / 1e9;

        foreach ($this->sloPoints[$context->actionClass] ?? [] as $id) {
            try {
                $this->recorder->record(new Input(
                    PointId::of(PointType::LogicAction, $id),
                    Observation::outcome(PointType::LogicAction, $this->outcome(ActionOutcome::of($failure)), $seconds),
                ));
            } catch (Throwable $exception) {
                $this->warn($context, PointType::LogicAction->value . ':' . $id, $exception);
            }
        }
    }

    private function warn(ActionContext $context, string $point, Throwable $exception): void
    {
        // Once per Action and exception class until kernel.reset: a storage outage must not flood the log.
        $exceptionClass = $exception::class;
        if (isset($this->warned[$context->actionClass][$exceptionClass])) {
            return;
        }

        $this->warned[$context->actionClass][$exceptionClass] = $exceptionClass;

        try {
            $this->logger->warning('SLO event of a logic action was not recorded.', ['action' => $context->actionClass, 'point' => $point, 'exception' => $exception]);
        } catch (Throwable) {
            // A broken logger must neither fail the Action nor replace its exception.
        }
    }

    private function outcome(ActionOutcome $outcome): Outcome
    {
        return match ($outcome) {
            ActionOutcome::Success => Outcome::Success,
            ActionOutcome::ExpectedFailure => Outcome::ExpectedFailure,
            ActionOutcome::Error => Outcome::Error,
        };
    }
}
