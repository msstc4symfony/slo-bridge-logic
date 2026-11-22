# Интеграции

- **slo-bundle** (`^1.0.0-rc.2`, локально path `../monitor-bundle`):
  - тег `msstc4symfony_slo.point` (`PointTag::TAG`) `{type: logic_action, id: <FQCN>, metric_label?: <FQCN>}` ставит
    `TagActionPointsPass` до discovery slo-bundle (priority -10); slo-bundle сам читает `#[Slo]`/`#[IgnoreMonitoring]`
    с класса тегированного сервиса; события пишутся на каждый `logic_action` id класса (свой тег приложения тоже);
  - запись — `Application\Port\EventRecorderInterface::record(new RecordEvent\Input($point, $observation))`; `record()` не
    бросает, а конструкторы `PointId`/`Observation`/`Input` могут — поэтому всё в одном `try` в `SloMiddleware`;
  - Strategy A пропускает запись (`RecordEvent`), dedicated-objectives пишут `SloMetric::EVENTS`
    (`symfony_slo_events_total`, labels `[slo, objective, revision, result]`, revision — 8 hex) через
    `MetricRecorderInterface` metrics-bundle;
  - `slo:coverage --format=json` (схема `monitor-bundle/doc/coverage-schema.json`): точки `kind: logic_action`,
    `point: <FQCN>`, `status`, `reason` (null только у monitored).
- **logic-bundle** (`^2.1`): Actions — сервисы с тегом `msstc4symfony_logic.action` (autoconfigure по
  `ActionInterface`); middleware — `#[AsActionMiddleware(priority)]`; обёртка Action реализует
  `MiddlewareChainInterface::middlewares()` (внешний первый) — так kernel-тест проверяет порядок
  `MetricsMiddleware` (400) → `SloMiddleware` (350) → `LoggingMiddleware`. `ActionOutcome::of()` классифицирует
  исключение (вкл. `ValidationFailedException`).
- **metrics-bridge-logic** (опционально, `require-dev` + `suggest`): `LogicMetric::ACTION_DURATION`
  (`logic_action_duration_histogram_seconds`, labels `[action, outcome]`, бакеты вкл. 0.25) — источник Strategy A;
  `action` = FQCN совпадает с `metric_label`, пока нет `ActionNameBuilderInterface`.
- **metrics-bundle** (`^2.3`, тянет sql-labeller): `PrometheusMetricRecorder` глотает сбои хранилища и логирует их на
  своём канале; бросающий сам recorder — не реальный сценарий (см. known-issues).
