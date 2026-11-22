<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBridgeLogic\Test\Fixtures;

use Msstc4Symfony\LogicBundle\Application\Action\ActionInterface;
use Msstc4Symfony\SloBundle\Application\Attribute\Availability;
use Msstc4Symfony\SloBundle\Application\Attribute\Latency;
use Msstc4Symfony\SloBundle\Application\Attribute\Slo;
use Msstc4Symfony\SloBundle\Domain\Enum\StrategyPreference;

/**
 * @implements ActionInterface<EchoOutput>
 */
#[Slo(name: 'payment.run', objectives: [new Availability(99.9), new Latency('200ms', 99.0)], strategy: StrategyPreference::Dedicated)]
#[Slo(name: 'payment.fast', objectives: [new Latency('100ms', 95.0)], strategy: StrategyPreference::Dedicated)]
final class PaymentAction implements ActionInterface
{
    public function __invoke(EchoInput $input): EchoOutput
    {
        return new EchoOutput($input->text);
    }
}
