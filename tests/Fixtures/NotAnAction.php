<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBridgeLogic\Test\Fixtures;

use Msstc4Symfony\SloBundle\Application\Attribute\Availability;
use Msstc4Symfony\SloBundle\Application\Attribute\Slo;

#[Slo(name: 'not_an_action.run', objectives: [new Availability(99.0)])]
final class NotAnAction
{
}
