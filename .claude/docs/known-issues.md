# Известные ловушки

- **`kernel.build_dir` в тестовом контейнере.** `PhpFileLoader` Symfony 7.4 читает этот параметр,
  8.x — нет; без него интеграционные тесты падают только в ячейке 7.4.
- **Теги для своих интерфейсов** регистрировать в `loadExtension()` через
  `registerForAutoconfiguration()`, а не `#[AutoconfigureTag]` на интерфейсе: атрибут на интерфейсе
  из vendor-пакета приложение не подхватывает.
- **`gh run watch` может вернуть 0 на упавшем прогоне.** Итог проверять через
  `gh run view <id> --json conclusion,jobs`.
- **`actions/checkout` по sha делает shallow-клон**; push из такого клона отклоняется как
  "fetch first" — нужен `fetch-depth: 0`.
- **Пороги Infection** (`infection-min-msi`, `infection-min-covered-msi` в `checks.yml`) = замер минус запас,
  с датой замера (UTC) в комментарии; пересчитывать при заметном изменении тестов.
- **`exec()` портит вывод с путями**: режет по строкам и срезает пробелы в конце строки, поэтому
  `git ls-files -z` через него теряет символы в именах. Читать через `proc_open` целиком. В тестах не
  читать stdout и stderr из двух pipe по очереди (deadlock при заполненном буфере) — stderr писать в файл.
- **Код должен разбираться на PHP 8.2** (bundle-standard v3, профиль `php82`): без типизированных констант
  (`const string X` — 8.3) и без `new X()->m()` / `new X()(...)` (8.4) — только `(new X())->m()`. PHPStan (`phpVersion.min: 80200`) ловит
  типизированную константу (`classConstant.nativeTypeNotSupported`), `new X()->m()` не ловит ни один
  инструмент на 8.4 — только `php -l` в job «minimal» (PHP 8.2) и ячейки PHPUnit на 8.2. Шаблоны
  Rector (`withPhpVersion(PHP_82)`) и CS-Fixer (`new_expression_parentheses`) обратно не поднимают.
  `#[Override]` (8.3) допустим: на 8.2 атрибут не инстанцируется. Функции 8.4 (`array_any/all/find`) —
  только с `symfony/polyfill-php84` в `require`.
- **`service('logger')->ignoreOnInvalid()` для `LoggerInterface $logger = new NullLogger()` не годится.** Без
  сервиса `logger` аргумент с ignore-on-invalid разрешается в `null` (default-значение параметра не используется), и
  типизированный ненулевой параметр отвергает его с `TypeError`. `$logger` оставлять на autowire (без сервиса
  применяется default `NullLogger`) и вешать тег `monolog.logger`; закреплено
  `ExtensionWiringTest::testTheMiddlewareWorksWithoutALoggerService`.
- **Синтетические сервисы в тестовом `ContainerBuilder`** задавать через `set()` после `compile()`: заданные до
  компиляции не находятся при создании сервиса из определения.
- **Unit-тест, исполняющий `src/Resources/config/services.php`, risky под coverage** (`beStrictAboutCoverageMetadata`,
  файл-замыкание нельзя указать в `#[CoversClass]`): `make test` зелёный, а `make infection` падает на начальном
  прогоне. Такие тесты живут в `tests/Integration/ExtensionWiringTest.php` с `#[CoversNothing]`.
- **«Недоступное хранилище» в kernel-тесте моделировать на уровне `Prometheus\Storage\Adapter`**
  (`UnreachableStorage`), а не бросающим `MetricRecorderInterface`: настоящий `PrometheusMetricRecorder` сам
  глотает сбои хранилища, а бросающий recorder вылетает из `ErrorCollector::incError()` через monolog
  `HandlerDecorator` metrics-bundle, когда `LoggingMiddleware` логирует ошибку Action, и подменяет её исключение.
  Это не путь SLO-кода; бросающий recorder нарушает реальный контракт.
- **Варианты `TestKernel`** (`metricsBridgeAfterSlo`, `unreachableStorage`) различаются и каталогом кэша, и
  `getContainerClass()`: с одним именем класса второе ядро того же процесса получило бы первый контейнер.
- **Эквивалентные мутанты (4), MSI 96 % на 2026-11-22 UTC, пороги CI 93:** в строке `$declaresSlo = …` у
  `TagActionPointsPass::actions()` — `getReflectionClass($class, false)` → `true`, `?->` → `->` и перестановка
  `!== []` (класс уже автозагружен `is_subclass_of`, `getAttributes()` всегда массив, результат читается как
  truthy); `parent::build()` в бандле (`AbstractBundle::build()` пуст). `infection.json5` закреплён стандартом
  байт-в-байт, поэтому исключить их там нельзя. Чтобы не плодить новые эквивалентные мутанты, в map-проверках через
  `isset` хранить значащее значение (класс), а не `true`: мутант `true`→`false` при `isset` не ловится.
- **Длительность в `SloMiddlewareTest`** проверяется точно через подставленные часы (`$clock`, нс): верхняя граница
  1 с флейкала, а без часов выживает мутант `hrtime(true) + $start`.
- **Warning при сбое записи — раз на пару (Action, класс исключения)** до `kernel.reset`; при нескольких id точки
  у одной Action в лог попадает только первый сбойный `point`. Сбой часов (старт или конец) или классификации
  относится ко всем точкам вызова: `point` = все `logic_action:<id>` через `, `, событие вызова не пишется.
