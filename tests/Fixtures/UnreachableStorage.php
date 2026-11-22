<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBridgeLogic\Test\Fixtures;

use Override;
use Prometheus\Storage\Adapter;
use RuntimeException;

/**
 * A Prometheus storage whose every call fails, as an unreachable Redis does.
 */
final readonly class UnreachableStorage implements Adapter
{
    #[Override]
    public function collect(): array
    {
        throw new RuntimeException('storage unreachable');
    }

    #[Override]
    public function updateSummary(array $data): void
    {
        throw new RuntimeException('storage unreachable');
    }

    #[Override]
    public function updateHistogram(array $data): void
    {
        throw new RuntimeException('storage unreachable');
    }

    #[Override]
    public function updateGauge(array $data): void
    {
        throw new RuntimeException('storage unreachable');
    }

    #[Override]
    public function updateCounter(array $data): void
    {
        throw new RuntimeException('storage unreachable');
    }

    #[Override]
    public function wipeStorage(): void
    {
        throw new RuntimeException('storage unreachable');
    }
}
