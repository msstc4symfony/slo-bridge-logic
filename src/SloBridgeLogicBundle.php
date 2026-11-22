<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBridgeLogic;

use Msstc4Symfony\SloBridgeLogic\DependencyInjection\CompilerPass\TagActionPointsPass;
use Override;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

final class SloBridgeLogicBundle extends AbstractBundle
{
    protected string $extensionAlias = 'msstc4symfony_slo_bridge_logic';

    #[Override]
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        $container->addCompilerPass(
            new TagActionPointsPass(),
            PassConfig::TYPE_BEFORE_OPTIMIZATION,
            TagActionPointsPass::PRIORITY,
        );
    }

    /**
     * @param array<array-key, mixed> $config
     */
    #[Override]
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        // The pass overwrites it; set here so services.php can reference it before the pass runs.
        $container->parameters()->set(TagActionPointsPass::SLO_POINTS_PARAMETER, []);
        $container->import(__DIR__ . '/Resources/config/services.php');
    }
}
