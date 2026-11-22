<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBridgeLogic\Test\Fixtures;

use Msstc4Symfony\LogicBundle\Application\Action\ActionInterface;
use Msstc4Symfony\SloBundle\Application\Attribute\Availability;
use Msstc4Symfony\SloBundle\Application\Attribute\Slo;

/**
 * @implements ActionInterface<EchoOutput>
 */
#[Slo(name: 'abstract.run', objectives: [new Availability(99.0)])]
abstract class AbstractAction implements ActionInterface
{
}
