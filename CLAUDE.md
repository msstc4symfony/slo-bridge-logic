# CLAUDE.md

Guidance for Claude Code in this repository. Deep references live under `.claude/docs/`.

## What this is

Symfony bundle (`msstc4symfony/slo-bridge-logic`, namespace `Msstc4Symfony\SloBridgeLogic`, extension alias
`msstc4symfony_slo_bridge_logic`, no configuration tree): Declares and measures msstc4symfony/slo-bundle SLOs on msstc4symfony/logic-bundle Actions. PHP >= 8.2, Symfony 7.4 / 8.x.
Library code only.

## Common commands

slo-bundle 1.0 is released: `COMPOSER=composer-ci.json composer install` resolves it from the vcs repo. For
unreleased slo-bundle work use the git-ignored local profile `COMPOSER=composer-local.json composer install`
(= `composer-ci.json` plus a path repo `../monitor-bundle`).
`--ignore-platform-req=php` is needed only on the author's machine (local PHP older than the
`roave/security-advisories` floor); it is not a standing instruction. `composer-ci.lock` is regenerated only at release.

- `make check` — `php -l`, PHPStan level 10, PHP-CS-Fixer, `composer validate --strict`,
  `composer audit`, Rector dry-run, deptrac. Run as `COMPOSER=composer-ci.json make check`.
- `make test` — unit + integration suites (kernel tests in `tests/Integration/KernelBridgeTest.php`);
  `make infection` (unit suite; thresholds in `.github/workflows/checks.yml`), `make fix`, `make regenerate-baseline`.
- `php ../bundle-standard/bin/verify-standard.php .` — standard compliance (the same check CI runs).

## Architecture in 60 seconds

- `SloBridgeLogicBundle` (`AbstractBundle`, no config tree) adds `TagActionPointsPass` (`TYPE_BEFORE_OPTIMIZATION`, priority 10)
  and imports `src/Resources/config/services.php`.
- `TagActionPointsPass` tags every `msstc4symfony_logic.action` service as a slo-bundle `logic_action` point (unless the
  application tagged it) and maps the Actions declaring `#[Slo]` to their `logic_action` point ids in the parameter
  `msstc4symfony_slo_bridge_logic.slo_points`; with an empty map it removes the middleware.
- `SloMiddleware` (`#[AsActionMiddleware(priority: 350)]`) records one slo-bundle event per call and point id,
  fail-open (warnings on channel `slo_bundle`, once per Action and exception class until `kernel.reset`).
- Layers and allowed dependencies are enforced by `deptrac.yaml`.

Details: `.claude/docs/architecture.md`. **Read `.claude/docs/known-issues.md` before chasing a
"weird" failure.**

## Pointers

- `.claude/docs/architecture.md` — layers, wiring, service ids.
- `.claude/docs/integrations.md` — slo-bundle, logic-bundle, metrics-bridge-logic, metrics-bundle contracts used.
- `.claude/docs/conventions.md` — layout, tests, commits.
- `.claude/docs/known-issues.md` — family-wide Symfony/CI traps, test-kernel and mutation notes.
