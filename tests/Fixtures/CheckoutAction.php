<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBridgeLogic\Test\Fixtures;

use Msstc4Symfony\LogicBundle\Application\Action\ActionInterface;
use Msstc4Symfony\SloBundle\Application\Attribute\Availability;
use Msstc4Symfony\SloBundle\Application\Attribute\Slo;
use Msstc4Symfony\SloBundle\Domain\Enum\StrategyPreference;

/**
 * The test kernel tags its service as the point logic_action:checkout itself.
 *
 * @implements ActionInterface<EchoOutput>
 */
#[Slo(name: 'checkout.run', objectives: [new Availability(99.0)], strategy: StrategyPreference::Dedicated)]
final class CheckoutAction implements ActionInterface
{
    public function __invoke(EchoInput $input): EchoOutput
    {
        return new EchoOutput($input->text);
    }
}
