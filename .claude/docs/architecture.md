# Архитектура

- `SloBridgeLogicBundle` — `AbstractBundle` без дерева конфигурации: `build()` добавляет `TagActionPointsPass`
  (`TYPE_BEFORE_OPTIMIZATION`, `TagActionPointsPass::PRIORITY` = 10: после автоконфигурации на 100, до discovery
  slo-bundle на -10), `loadExtension()` ставит параметр `msstc4symfony_slo_bridge_logic.slo_points` = `[]` (pass его перезаписывает) и импортирует `src/Resources/config/services.php`.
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
  - параметр `msstc4symfony_slo_bridge_logic.slo_points` — карта точек (ниже); его читает `SloMiddleware` (`$sloPoints`).
- `SloMiddleware` (`src/Infrastructure/Slo/`, `#[AsActionMiddleware(priority: 350)]`, `PRIORITY` = 350 — внутри
  `MetricsMiddleware` metrics-bridge-logic на 400):
  - `supports()` — только классы из `$sloPoints`; Actions без `#[Slo]` не получают таймер;
  - `handle()` — `hrtime(true)`, `$next`, исключение пробрасывается тем же экземпляром, запись в `finally`;
    одна запись `Input(PointId(logic_action, <FQCN>), Observation::outcome(...))` на вызов — раздачу по нескольким
    `#[Slo]` делает slo-bundle; `ActionOutcome` (logic-bundle, вкл. `ValidationFailedException` Symfony) → `Outcome`
    исчерпывающим `match`;
  - fail-open: построение `PointId`/`Observation`/`Input` и `record()` в одном `try`; сбой — `warning`
    «SLO event of a logic action was not recorded.» `{action, exception}`, сам вызов логгера тоже в `try`;
  - wiring: autowire + autoconfigure, `$sloPoints` = `param(SLO_POINTS_PARAMETER)`, тег `kernel.reset`, `$logger` автовайрится с тегом
    `monolog.logger` channel `slo_bundle` (см. known-issues про `ignoreOnInvalid`).
- Автоконфигурированные и загруженные через `load()` Actions к priority 10 уже имеют разрешимый класс (instanceof
  применён на 100) — закреплено `KernelBridgeTest::testResourceLoadedActionsAreMappedForTheMiddleware`.
- **Карта точек (CR-001):** параметр `msstc4symfony_slo_bridge_logic.slo_points` (`SLO_POINTS_PARAMETER`) =
  `array<class-string<Action>, non-empty-list<non-empty-string>>`, ksort, ids sort — для каждого класса с `#[Slo]`
  все id точек `logic_action` его сервисов: FQCN, если тег поставил бридж, или id тегов приложения (тогда FQCN нет).
  Теги приложения другого типа не дают id; класс без единого `logic_action` id не попадает в карту и не измеряется.
  Пустая карта → pass удаляет определение `SloMiddleware` (WrapActionsPass logic-bundle на priority 0 его уже не видит).
- `SloMiddleware` (после CR-004/009): `supports()` = `isset($sloPoints[class])`; `handle()` пишет один `Input` на
  каждый id, каждый в своём `try`; часы — `?Closure(): int|float` (нс, по умолчанию `hrtime(true)`), в тестах
  подставляются; warning — раз на пару (класс Action, класс исключения), карта `$warned[action][exceptionClass]`, до `reset()` (`ResetInterface`, тег
  `kernel.reset`), контекст `{action, point: "logic_action:<id>", exception}`. Класс `final`, не `readonly`.
- Слои (`deptrac.yaml`) — копия `bundle-standard/templates/deptrac.yaml` с полным каноническим ruleset;
  `BundleRoot` = `^…\\SloBridgeLogicBundle$`. `verify-standard` сверяет его с шаблоном.
- `#[Override]` на всех переопределениях — PHPStan `checkMissingOverrideMethodAttribute` из шаблона.
