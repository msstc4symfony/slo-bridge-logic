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
use Throwable;

/**
 * Records one observation per call; fanning it out to every #[Slo] of the Action is slo-bundle's job.
 *
 * @internal
 */
#[AsActionMiddleware(priority: self::PRIORITY)]
final readonly class SloMiddleware implements ActionMiddlewareInterface
{
    public const PRIORITY = 350;

    /**
     * @param list<class-string<ActionInterface<OutputInterface>>> $sloActions Actions declaring at least one #[Slo]
     */
    public function __construct(
        private EventRecorderInterface $recorder,
        private LoggerInterface $logger = new NullLogger(),
        private array $sloActions = [],
    ) {
    }

    #[Override]
    public function supports(ActionContext $context): bool
    {
        return \in_array($context->actionClass, $this->sloActions, true);
    }

    #[Override]
    public function handle(InputInterface $input, ActionContext $context, Closure $next): OutputInterface
    {
        $start = hrtime(true);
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

    private function record(ActionContext $context, ?Throwable $failure, int|float $start): void
    {
        $seconds = (hrtime(true) - $start) / 1e9;

        try {
            $this->recorder->record(new Input(
                PointId::of(PointType::LogicAction, $context->actionClass),
                Observation::outcome(PointType::LogicAction, $this->outcome(ActionOutcome::of($failure)), $seconds),
            ));
        } catch (Throwable $exception) {
            $this->warn($context, $exception);
        }
    }

    private function warn(ActionContext $context, Throwable $exception): void
    {
        try {
            $this->logger->warning('SLO event of a logic action was not recorded.', ['action' => $context->actionClass, 'exception' => $exception]);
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
