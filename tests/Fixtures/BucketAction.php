<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBridgeLogic\Test\Fixtures;

use Msstc4Symfony\LogicBundle\Application\Action\ActionInterface;
use Msstc4Symfony\SloBundle\Application\Attribute\Availability;
use Msstc4Symfony\SloBundle\Application\Attribute\Latency;
use Msstc4Symfony\SloBundle\Application\Attribute\Slo;

/**
 * @implements ActionInterface<EchoOutput>
 */
#[Slo(name: 'bucket.run', objectives: [new Availability(99.9), new Latency('250ms', 99.0)])]
final class BucketAction implements ActionInterface
{
    public function __invoke(EchoInput $input): EchoOutput
    {
        return new EchoOutput($input->text);
    }
}
