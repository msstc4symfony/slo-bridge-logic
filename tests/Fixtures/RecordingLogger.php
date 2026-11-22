<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBridgeLogic\Test\Fixtures;

use Override;
use Psr\Log\AbstractLogger;
use Stringable;
use Throwable;

/**
 * @phpstan-type LogRecord array{level: string, message: string, context: array<array-key, mixed>}
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<LogRecord> */
    public array $records = [];

    public function __construct(
        private readonly ?Throwable $failure = null,
    ) {
    }

    /**
     * @param array<array-key, mixed> $context
     */
    #[Override]
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        $this->records[] = ['level' => \is_string($level) ? $level : '', 'message' => (string) $message, 'context' => $context];
    }
}
