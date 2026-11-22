# CLAUDE.md

Guidance for Claude Code in this repository. Deep references live under `.claude/docs/`.

## What this is

Symfony bundle (`msstc4symfony/slo-bridge-logic`, namespace `Msstc4Symfony\SloBridgeLogic`, extension alias
`msstc4symfony_slo_bridge_logic`, no configuration tree): Declares and measures msstc4symfony/slo-bundle SLOs on msstc4symfony/logic-bundle Actions. PHP >= 8.2, Symfony 7.4 / 8.x.
Library code only.

## Common commands

slo-bundle 1.0.0-rc.2 is unreleased: develop against the git-ignored local profile
`COMPOSER=composer-local.json composer install` (path repo `../monitor-bundle`).

- `make check` — `php -l`, PHPStan level 10, PHP-CS-Fixer, `composer validate --strict`,
  `composer audit`, Rector dry-run, deptrac. Run as `COMPOSER=composer-local.json make check`.
- `make test` — unit + integration suites; `make infection`, `make fix`, `make regenerate-baseline`.
- `php ../bundle-standard/bin/verify-standard.php .` — standard compliance (the same check CI runs).

## Architecture in 60 seconds

- `SloBridgeLogicBundle` (`AbstractBundle`, no config tree) adds `TagActionPointsPass` (`TYPE_BEFORE_OPTIMIZATION`, priority 10)
  and imports `src/Resources/config/services.php`.
- `TagActionPointsPass` tags every `msstc4symfony_logic.action` service as a slo-bundle `logic_action` point and stores the
  Actions declaring `#[Slo]` in the parameter `msstc4symfony_slo_bridge_logic.slo_actions`.
- Layers and allowed dependencies are enforced by `deptrac.yaml`.

Details: `.claude/docs/architecture.md`. **Read `.claude/docs/known-issues.md` before chasing a
"weird" failure.**

## Pointers

- `.claude/docs/architecture.md` — layers, wiring, service ids.
- `.claude/docs/conventions.md` — layout, tests, commits.
- `.claude/docs/known-issues.md` — family-wide Symfony/CI traps.
