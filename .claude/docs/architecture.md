# Архитектура

- `SloBridgeLogicBundle` — `AbstractBundle` без дерева конфигурации: `build()` добавляет `TagActionPointsPass`
  (`TYPE_BEFORE_OPTIMIZATION`, `TagActionPointsPass::PRIORITY` = 10: после автоконфигурации на 100, до discovery
  slo-bundle на -10), `loadExtension()` ставит параметр `msstc4symfony_slo_bridge_logic.slo_actions` = `[]` (pass его перезаписывает) и импортирует `src/Resources/config/services.php`.
- `TagActionPointsPass` (`src/DependencyInjection/CompilerPass/`):
  - без сервиса `EventRecorderInterface` (slo-bundle) или `ActionNameResolver` (logic-bundle) — `LogicException`
    «SloBridgeLogicBundle needs …: register … in config/bundles.php.»;
  - `LOGIC_ACTION_TAG` — литерал, т.к. `WrapActionsPass::ACTION_TAG` logic-bundle `@internal`; равенство закреплено
    `testTheActionTagMatchesLogicBundle`.
  - Actions ищет как `WrapActionsPass::actions()` logic-bundle (тег `msstc4symfony_logic.action`, без abstract и
    декорирующих определений, класс через parameter bag, `is_subclass_of(ActionInterface)`), id сервисов по `sort`;
  - каждой Action — тег `msstc4symfony_slo.point` `{type: logic_action, id: <FQCN>, metric_label: <FQCN>}`;
    `metric_label` опускается, если есть неабстрактный сервис с тегом `ActionNameBuilderInterface::class` (имя билдера на этапе
    компиляции неизвестно — такие SLO идут в dedicated);
  - класс с несколькими сервисами тегируется один раз (первый id); если хоть один сервис класса уже несёт тег точки
    (поставило приложение), класс не тегируется вовсе — иначе дубль id точки ломает компиляцию;
  - параметр `msstc4symfony_slo_bridge_logic.slo_actions` — отсортированный список классов Actions с хотя бы одним
    class-level `#[Slo]` (включая уже тегированные приложением); его читает `SloMiddleware` (`$sloActions`).
- `SloMiddleware` (`src/Infrastructure/Slo/`, `#[AsActionMiddleware(priority: 350)]`, `PRIORITY` = 350 — внутри
  `MetricsMiddleware` metrics-bridge-logic на 400):
  - `supports()` — только классы из `$sloActions`; Actions без `#[Slo]` не получают таймер;
  - `handle()` — `hrtime(true)`, `$next`, исключение пробрасывается тем же экземпляром, запись в `finally`;
    одна запись `Input(PointId(logic_action, <FQCN>), Observation::outcome(...))` на вызов — раздачу по нескольким
    `#[Slo]` делает slo-bundle; `ActionOutcome` (logic-bundle, вкл. `ValidationFailedException` Symfony) → `Outcome`
    исчерпывающим `match`;
  - fail-open: построение `PointId`/`Observation`/`Input` и `record()` в одном `try`; сбой — `warning`
    «SLO event of a logic action was not recorded.» `{action, exception}`, сам вызов логгера тоже в `try`;
  - wiring: autowire + autoconfigure, `$sloActions` = `param(SLO_ACTIONS_PARAMETER)`, `$logger` автовайрится с тегом
    `monolog.logger` channel `slo_bundle` (см. known-issues про `ignoreOnInvalid`).
- Автоконфигурированные и загруженные через `load()` Actions к priority 10 уже имеют разрешимый класс (instanceof
  применён на 100) — закреплено `KernelBridgeTest::testResourceLoadedActionsAreListedForTheMiddleware`.
- Слои (`deptrac.yaml`) — копия `bundle-standard/templates/deptrac.yaml` с полным каноническим ruleset;
  `BundleRoot` = `^…\\SloBridgeLogicBundle$`. `verify-standard` сверяет его с шаблоном.
- `#[Override]` на всех переопределениях — PHPStan `checkMissingOverrideMethodAttribute` из шаблона.
