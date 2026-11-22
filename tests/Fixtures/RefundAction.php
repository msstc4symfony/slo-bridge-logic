<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBridgeLogic\Test\Fixtures;

use Msstc4Symfony\LogicBundle\Application\Action\ActionInterface;
use Msstc4Symfony\SloBundle\Application\Attribute\Availability;
use Msstc4Symfony\SloBundle\Application\Attribute\Slo;
use Msstc4Symfony\SloBundle\Domain\Enum\StrategyPreference;

/**
 * @implements ActionInterface<EchoOutput>
 */
#[Slo(name: 'refund.run', objectives: [new Availability(99.0)], strategy: StrategyPreference::Dedicated)]
final class RefundAction implements ActionInterface
{
    public function __invoke(EchoInput $input): EchoOutput
    {
        throw new RejectedPayment('card declined');
    }
}
