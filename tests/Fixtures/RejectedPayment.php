<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBridgeLogic\Test\Fixtures;

use Msstc4Symfony\LogicBundle\Application\Action\ExpectedFailureInterface;
use RuntimeException;

final class RejectedPayment extends RuntimeException implements ExpectedFailureInterface
{
}
