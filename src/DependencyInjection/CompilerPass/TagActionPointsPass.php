<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBridgeLogic\DependencyInjection\CompilerPass;

use LogicException;
use Msstc4Symfony\LogicBundle\Application\Action\ActionInterface;
use Msstc4Symfony\LogicBundle\Application\Action\ActionNameResolver;
use Msstc4Symfony\LogicBundle\Application\Action\OutputInterface;
use Msstc4Symfony\LogicBundle\Application\Logging\Builder\ActionNameBuilderInterface;
use Msstc4Symfony\LogicBundle\LogicBundle;
use Msstc4Symfony\SloBundle\Application\Attribute\Slo;
use Msstc4Symfony\SloBundle\Application\Discovery\PointTag;
use Msstc4Symfony\SloBundle\Application\Port\EventRecorderInterface;
use Msstc4Symfony\SloBundle\Domain\Enum\PointType;
use Msstc4Symfony\SloBundle\SloBundle;
use Override;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * Tags every logic-bundle Action as a logic_action point (id = Action class) and lists the Actions declaring #[Slo].
 *
 * @internal
 */
final readonly class TagActionPointsPass implements CompilerPassInterface
{
    public const PRIORITY = 10;

    /** Literal copy: logic-bundle's WrapActionsPass::ACTION_TAG is @internal. */
    public const LOGIC_ACTION_TAG = 'msstc4symfony_logic.action';

    /** Sorted list<class-string<ActionInterface<OutputInterface>>> of the Actions the SLO middleware measures. */
    public const SLO_ACTIONS_PARAMETER = 'msstc4symfony_slo_bridge_logic.slo_actions';

    #[Override]
    public function process(ContainerBuilder $container): void
    {
        if (!$container->has(EventRecorderInterface::class)) {
            throw new LogicException(sprintf('SloBridgeLogicBundle needs SloBundle: register %s in config/bundles.php.', SloBundle::class));
        }

        if (!$container->has(ActionNameResolver::class)) {
            throw new LogicException(sprintf('SloBridgeLogicBundle needs LogicBundle: register %s in config/bundles.php.', LogicBundle::class));
        }

        $actions = $this->actions($container);
        // A name builder's output is unknown at compile time, so the Action histogram label cannot be predicted.
        $withMetricLabel = !$this->hasActionNameBuilder($container);

        $pointClasses = [];
        foreach ($actions as [$definition, $class]) {
            if ($definition->hasTag(PointTag::TAG)) {
                $pointClasses[$class] = true;
            }
        }

        $sloActions = [];
        foreach ($actions as [$definition, $class, $declaresSlo]) {
            if ($declaresSlo) {
                $sloActions[$class] = $class;
            }

            // slo-bundle rejects two points with one id, and the application's own tag wins.
            if (isset($pointClasses[$class])) {
                continue;
            }

            $pointClasses[$class] = true;
            $attributes = [PointTag::TYPE => PointType::LogicAction->value, PointTag::ID => $class];
            if ($withMetricLabel) {
                $attributes[PointTag::METRIC_LABEL] = $class;
            }

            $definition->addTag(PointTag::TAG, $attributes);
        }

        sort($sloActions);
        $container->setParameter(self::SLO_ACTIONS_PARAMETER, $sloActions);
    }

    private function hasActionNameBuilder(ContainerBuilder $container): bool
    {
        foreach (array_keys($container->findTaggedServiceIds(ActionNameBuilderInterface::class)) as $id) {
            if (!$container->getDefinition($id)->isAbstract()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mirrors logic-bundle WrapActionsPass::actions(), in service id order so the tagged service is deterministic.
     *
     * @return list<array{Definition, class-string<ActionInterface<OutputInterface>>, bool}>
     */
    private function actions(ContainerBuilder $container): array
    {
        $ids = array_keys($container->findTaggedServiceIds(self::LOGIC_ACTION_TAG));
        sort($ids);

        $actions = [];
        foreach ($ids as $id) {
            $definition = $container->getDefinition($id);
            if ($definition->isAbstract() || $definition->getDecoratedService() !== null) {
                continue;
            }

            $class = $container->getParameterBag()->resolveValue($definition->getClass() ?? $id);
            if (!is_string($class) || !is_subclass_of($class, ActionInterface::class)) {
                continue;
            }

            // getReflectionClass() also tracks the file, so editing #[Slo] rebuilds the container.
            $declaresSlo = ($container->getReflectionClass($class, false)?->getAttributes(Slo::class) ?? []) !== [];
            $actions[] = [$definition, $class, $declaresSlo];
        }

        return $actions;
    }
}
