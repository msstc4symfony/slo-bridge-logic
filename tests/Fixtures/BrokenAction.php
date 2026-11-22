<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBridgeLogic\Test\Fixtures;

use Msstc4Symfony\LogicBundle\Application\Action\ActionInterface;
use Msstc4Symfony\SloBundle\Application\Attribute\Availability;
use Msstc4Symfony\SloBundle\Application\Attribute\Slo;
use Msstc4Symfony\SloBundle\Domain\Enum\StrategyPreference;
use RuntimeException;

/**
 * @implements ActionInterface<EchoOutput>
 */
#[Slo(name: 'broken.run', objectives: [new Availability(99.0)], strategy: StrategyPreference::Dedicated)]
final class BrokenAction implements ActionInterface
{
    private static ?RuntimeException $failure = null;

    public function __invoke(EchoInput $input): EchoOutput
    {
        throw self::failure();
    }

    /**
     * One instance per process, so a test can prove the pipeline rethrows it unchanged.
     */
    public static function failure(): RuntimeException
    {
        return self::$failure ??= new RuntimeException('boom');
    }
}
