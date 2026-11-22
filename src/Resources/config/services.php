<?php

declare(strict_types=1);

use Msstc4Symfony\SloBridgeLogic\DependencyInjection\CompilerPass\TagActionPointsPass;
use Msstc4Symfony\SloBridgeLogic\Infrastructure\Slo\SloMiddleware;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    $services->defaults()->autowire()->autoconfigure();

    // $logger stays autowired: without a logger service the NullLogger default applies
    // (ignoreOnInvalid would pass null).
    $services->set(SloMiddleware::class)
        ->arg('$sloPoints', param(TagActionPointsPass::SLO_POINTS_PARAMETER))
        ->tag('monolog.logger', ['channel' => 'slo_bundle'])
        ->tag('kernel.reset', ['method' => 'reset'])
    ;
};
