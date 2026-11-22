# Changelog

## [1.0.0-rc.1] - 2026-11-22

- Added: every logic-bundle Action service is tagged as a slo-bundle `logic_action` point (id and `metric_label` =
  the Action FQCN; no `metric_label` when an `ActionNameBuilderInterface` is registered); services the application
  already tagged are left alone.
- Added: `SloMiddleware` (priority 350) records one event per call of an Action declaring `#[Slo]`, fail-open, logging
  failures on the `slo_bundle` channel.
- Added: with metrics-bridge-logic, objectives expressible over the Action duration histogram use it (Strategy A) in
  any bundle order.
