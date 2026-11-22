<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBridgeLogic\Test\Fixtures;

use Msstc4Symfony\LogicBundle\Application\Action\ActionInterface;
use Msstc4Symfony\SloBundle\Application\Attribute\IgnoreMonitoring;

/**
 * @implements ActionInterface<EchoOutput>
 */
#[IgnoreMonitoring(reason: 'internal')]
final class IgnoredAction implements ActionInterface
{
    public function __invoke(EchoInput $input): EchoOutput
    {
        return new EchoOutput($input->text);
    }
}
