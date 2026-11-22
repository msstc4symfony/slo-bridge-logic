<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBridgeLogic\Test\Fixtures;

use Msstc4Symfony\SloBundle\Application\Evaluation\RecordEvent\Input;
use Msstc4Symfony\SloBundle\Application\Port\EventRecorderInterface;
use Override;
use Throwable;

/**
 * A failure simulates a recorder breaking its fail-open contract.
 */
final class RecordingEventRecorder implements EventRecorderInterface
{
    /** @var list<Input> */
    public array $inputs = [];

    public function __construct(
        private readonly ?Throwable $failure = null,
    ) {
    }

    #[Override]
    public function record(Input $input): void
    {
        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        $this->inputs[] = $input;
    }
}
