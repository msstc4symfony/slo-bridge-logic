# Соглашения

- Use-case — каталог `src/Application/<Aggregate>/<UseCase>/` с `Action` (`final readonly`, `__invoke(Input): Output`),
  `Input` (инварианты в конструкторе) и `Output`.
- Тесты: `tests/Unit/<Класс>Test.php` на голом `ContainerBuilder` (без исполнения `services.php`), фикстуры в
  `tests/Fixtures/`. `tests/Integration/`: `ExtensionWiringTest` (загрузка расширения, `#[CoversNothing]`) и
  `KernelBridgeTest` на `Kernel/TestKernel` (Framework, Monolog, Metrics, Slo, Logic, бридж и metrics-bridge-logic,
  если установлен; `inmemory://`, `MetricRecorderInterface` → публичный `RecordingMetricRecorder`). Фикстуры Actions
  `tests/Fixtures/*Action.php` грузятся в ядро через `load()` с autoconfigure — как в приложениях; новая Action-фикстура
  автоматически попадает в ядро (и в `testResourceLoadedActionsAreMappedForTheMiddleware`, если несёт `#[Slo]`); `CheckoutAction` ядро
  перерегистрирует с тегом точки приложения `logic_action:checkout`. Дефолтное ядро поднимается лениво (`kernel()`).
- Пропускаются только тесты, которым нужна опциональная библиотека (metrics-bridge-logic, validator).
- Файлы инструментов байт-в-байт из `bundle-standard/templates`; менять их можно только в стандарте. Исключения:
  `phpstan.dist.neon` — свой `level:` (здесь 10, в шаблоне 9); `deptrac.yaml` — значение `BundleRoot` и
  комментарии (сравнивается разобранный YAML), ruleset можно сузить.
- Коммиты — одна строка на английском, ≤ 20 слов; теги `vX.Y.Z`.
