<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBridgeLogic\DependencyInjection\CompilerPass;

use LogicException;
use Msstc4Symfony\LogicBundle\Application\Action\ActionInterface;
use Msstc4Symfony\LogicBundle\Application\Action\ActionNameResolver;
use Msstc4Symfony\LogicBundle\Application\Action\OutputInterface;
use Msstc4Symfony\LogicBundle\Application\Logging\Builder\ActionNameBuilderInterface;
use Msstc4Symfony\LogicBundle\LogicBundle;
use Msstc4Symfony\SloBridgeLogic\Infrastructure\Slo\SloMiddleware;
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
 * Tags every logic-bundle Action as a logic_action point (id = Action class) and maps the Actions declaring #[Slo]
 * to their point ids.
 *
 * @internal
 */
final readonly class TagActionPointsPass implements CompilerPassInterface
{
    public const PRIORITY = 10;

    /** Literal copy: logic-bundle's WrapActionsPass::ACTION_TAG is @internal. */
    public const LOGIC_ACTION_TAG = 'msstc4symfony_logic.action';

    /**
     * array<class-string<ActionInterface<OutputInterface>>, non-empty-list<non-empty-string>>, sorted: every Action
     * declaring #[Slo] mapped to the logic_action point ids its services carry.
     */
    public const SLO_POINTS_PARAMETER = 'msstc4symfony_slo_bridge_logic.slo_points';

    #[Override]
    public function process(ContainerBuilder $container): void
    {
        if (!$container->has(EventRecorderInterface::class)) {
            throw new LogicException(\sprintf('SloBridgeLogicBundle needs SloBundle: register %s in config/bundles.php.', SloBundle::class));
        }

        if (!$container->has(ActionNameResolver::class)) {
            throw new LogicException(\sprintf('SloBridgeLogicBundle needs LogicBundle: register %s in config/bundles.php.', LogicBundle::class));
        }

        $actions = $this->actions($container);
        // A name builder's output is unknown at compile time, so the Action histogram label cannot be predicted.
        $withMetricLabel = !$this->hasActionNameBuilder($container);

        $pointIds = [];
        $handled = [];
        foreach ($actions as [$definition, $class]) {
            foreach ($definition->getTag(PointTag::TAG) as $attributes) {
                $handled[$class] = $class;
                $id = \is_array($attributes) ? $attributes[PointTag::ID] ?? null : null;
                if (\is_string($id) && $id !== '' && ($attributes[PointTag::TYPE] ?? null) === PointType::LogicAction->value) {
                    $pointIds[$class][] = $id;
                }
            }
        }

        $sloClasses = [];
        foreach ($actions as [$definition, $class, $declaresSlo]) {
            if ($declaresSlo) {
                $sloClasses[$class] = $class;
            }

            // slo-bundle rejects two points with one id, and the application's own tag wins.
            if (isset($handled[$class])) {
                continue;
            }

            $handled[$class] = $class;
            $pointIds[$class][] = $class;
            $attributes = [PointTag::TYPE => PointType::LogicAction->value, PointTag::ID => $class];
            if ($withMetricLabel) {
                $attributes[PointTag::METRIC_LABEL] = $class;
            }

            $definition->addTag(PointTag::TAG, $attributes);
        }

        $sloPoints = [];
        foreach ($sloClasses as $class) {
            if (isset($pointIds[$class])) {
                // slo-bundle rejects duplicate point ids, so the ids of one class are already unique.
                $ids = $pointIds[$class];
                sort($ids);
                $sloPoints[$class] = $ids;
            }
        }

        ksort($sloPoints);
        $container->setParameter(self::SLO_POINTS_PARAMETER, $sloPoints);
        if ($sloPoints === []) {
            // Nothing to measure: no Action pipeline should even consider the middleware.
            $container->removeDefinition(SloMiddleware::class);
        }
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
            if (!\is_string($class) || !is_subclass_of($class, ActionInterface::class)) {
                continue;
            }

            // getReflectionClass() also tracks the file, so editing #[Slo] rebuilds the container.
            $declaresSlo = ($container->getReflectionClass($class, false)?->getAttributes(Slo::class) ?? []) !== [];
            $actions[] = [$definition, $class, $declaresSlo];
        }

        return $actions;
    }
}
