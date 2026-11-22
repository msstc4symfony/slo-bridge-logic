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
 *
 * @phpstan-type ActionEntry array{Definition, class-string<ActionInterface<OutputInterface>>, bool}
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

    private const MISSING_BUNDLE = 'SloBridgeLogicBundle needs %s: register %s in config/bundles.php.';

    #[Override]
    public function process(ContainerBuilder $container): void
    {
        if (!$container->has(EventRecorderInterface::class)) {
            throw new LogicException(\sprintf(self::MISSING_BUNDLE, 'SloBundle', SloBundle::class));
        }

        if (!$container->has(ActionNameResolver::class)) {
            throw new LogicException(\sprintf(self::MISSING_BUNDLE, 'LogicBundle', LogicBundle::class));
        }

        $actions = $this->actions($container);
        $withMetricLabel = !$this->hasActionNameBuilder($container);
        $pointIds = $this->tagUntaggedActions($actions, $this->applicationPointIds($actions), $withMetricLabel);
        $sloPoints = $this->sloPoints($actions, $pointIds);

        $container->setParameter(self::SLO_POINTS_PARAMETER, $sloPoints);
        if ($sloPoints === []) {
            // Nothing to measure: no Action pipeline should even consider the middleware.
            $container->removeDefinition(SloMiddleware::class);
        }
    }

    /**
     * Every class whose services the application tagged as a point, with the logic_action ids among those tags.
     *
     * @param list<ActionEntry> $actions
     *
     * @return array<class-string<ActionInterface<OutputInterface>>, list<non-empty-string>>
     */
    private function applicationPointIds(array $actions): array
    {
        $pointIds = [];
        foreach ($actions as [$definition, $class]) {
            foreach ($definition->getTag(PointTag::TAG) as $attributes) {
                $ids = $pointIds[$class] ?? [];
                // Definition::getTag() is typed as a bare array, so its entries need narrowing.
                if (\is_array($attributes) && ($attributes[PointTag::TYPE] ?? null) === PointType::LogicAction->value) {
                    $id = $attributes[PointTag::ID] ?? null;
                    if (\is_string($id) && $id !== '') {
                        $ids[] = $id;
                    }
                }

                $pointIds[$class] = $ids;
            }
        }

        return $pointIds;
    }

    /**
     * Tags the first service of each class the application left alone; its point id is the class.
     *
     * @param list<ActionEntry> $actions
     * @param array<class-string<ActionInterface<OutputInterface>>, list<non-empty-string>> $pointIds
     *
     * @return array<class-string<ActionInterface<OutputInterface>>, list<non-empty-string>>
     */
    private function tagUntaggedActions(array $actions, array $pointIds, bool $withMetricLabel): array
    {
        foreach ($actions as [$definition, $class]) {
            // slo-bundle rejects two points with one id, and the application's own tag wins.
            if (isset($pointIds[$class])) {
                continue;
            }

            $pointIds[$class] = [$class];
            $attributes = [PointTag::TYPE => PointType::LogicAction->value, PointTag::ID => $class];
            // A name builder's output is unknown at compile time, so the Action histogram label cannot be predicted.
            if ($withMetricLabel) {
                $attributes[PointTag::METRIC_LABEL] = $class;
            }

            $definition->addTag(PointTag::TAG, $attributes);
        }

        return $pointIds;
    }

    /**
     * @param list<ActionEntry> $actions
     * @param array<class-string<ActionInterface<OutputInterface>>, list<non-empty-string>> $pointIds
     *
     * @return array<class-string<ActionInterface<OutputInterface>>, non-empty-list<non-empty-string>>
     */
    private function sloPoints(array $actions, array $pointIds): array
    {
        $sloPoints = [];
        foreach ($actions as [, $class, $declaresSlo]) {
            $ids = $pointIds[$class] ?? [];
            if ($declaresSlo && $ids !== []) {
                // slo-bundle rejects duplicate point ids, so the ids of one class are already unique.
                sort($ids);
                $sloPoints[$class] = $ids;
            }
        }

        ksort($sloPoints);

        return $sloPoints;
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
     * @return list<ActionEntry>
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
