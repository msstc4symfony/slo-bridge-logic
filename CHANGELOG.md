# Changelog

## [1.0.0] - 2026-11-22

- Changed: requires slo-bundle ^1.0 (stable).

## [1.0.0-rc.1] - 2026-11-22

- Added: every logic-bundle Action service is tagged as a slo-bundle `logic_action` point (id and `metric_label` =
  the Action FQCN; no `metric_label` when an `ActionNameBuilderInterface` is registered); services the application
  already tagged are left alone and measured under their `logic_action` ids.
- Added: `SloMiddleware` (priority 350) records one event per call and point id of an Action declaring `#[Slo]`,
  fail-open, warning once per Action and exception class (reset on `kernel.reset`) on the `slo_bundle` channel; it is
  removed when no Action declares `#[Slo]`.
- Added: with metrics-bridge-logic, objectives expressible over the Action duration histogram use it (Strategy A) in
  any bundle order.
