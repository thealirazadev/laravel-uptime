# Changelog

All notable changes to this project are documented here. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project aims to follow
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

There are no tagged releases yet; the project ships from `main`. The entry below describes the
functionality that currently exists.

## [Unreleased]

### Added

- **Operator access.** Session-based login/logout with no public registration; operators are
  created from the CLI with `php artisan uptime:user`. All dashboard routes are behind `auth`.
- **Monitor management.** CRUD for HTTP/HTTPS monitors with server-side validation (URL scheme,
  interval set, timeout, expected status, expected keyword, confirmation threshold) and a pause
  toggle.
- **Overlap-safe check engine.** `uptime:dispatch-checks` claims due monitors with a conditional
  `next_check_at` update and dispatches `RunHttpCheck` only on a one-row claim; the job holds a
  per-monitor `WithoutOverlapping` lock sized to its worst-case redirect runtime. A failing target
  is recorded as a failed check, never an unhandled job exception.
- **Incident lifecycle.** `Monitor::applyCheckResult` applies confirmation thresholds, opens an
  incident on confirmed downtime (with the streak's first-failure `started_at`), and closes it on
  confirmed recovery, recording a timeline of events.
- **Alerts.** Mail, Slack incoming webhook, and signed generic webhook channels with per-type
  encrypted config and masked secrets; per-monitor routing; a "send test" action. Delivery runs in
  the `SendAlert` job with retries and backoff. De-duplication is structural - alerts fire only on
  the incident open and close transitions - and one channel's failure never blocks another.
- **SSL expiry monitoring.** A daily certificate check stores the expiry and warns through the
  monitor's channels once per crossed threshold, resetting on renewal. TLS read failures are logged
  without alerting and never open an incident.
- **Rollups and retention.** `uptime:rollup hour|day` upserts idempotent aggregates and
  `uptime:prune` removes raw checks and stale rollups past their retention windows, scheduled with
  rollup strictly before prune.
- **Public status pages.** Per-group HTML status page and a JSON twin sharing one ~60-second cached
  data builder, served only for public groups, with identical 404s for unknown and non-public
  slugs and no leakage of monitor URLs, operator identity, or raw error text.
- **Charts.** Server-rendered inline SVG response-time and uptime charts on the monitor detail,
  built from rollups with an honest "not enough data yet" empty state; no JavaScript charting
  library or build step.
- **Maintenance windows.** Windows target monitors directly or through their group; while one is
  active, checks still run but no incident opens or closes and no alert is sent, and the status
  page marks the covered monitors "Under maintenance".
- **Hardening.** Per-IP rate limiting on login and the status pages with a consistent JSON error
  envelope on 429; custom 404/429/500 pages; structured logging throughout.
- **Project support files.** CI running the Pint and Pest gates, a Dependabot config, a security
  policy, a demo seeder and screenshot capture script, and this contributing/conduct/changelog set.

### Fixed

- **Migrations run on MySQL.** The maintenance window pivot tables' unique indexes now have
  short explicit names; Laravel's generated names ran past MySQL's 64-character limit, so
  `php artisan migrate` failed on a fresh MySQL 8 install. CI now runs the suite on MySQL 8 too.
- **No early redelivery on Redis or beanstalkd.** Their `retry_after` now defaults to 240 s, above
  the check job's 195 s timeout, as the database queue's already did.
- **Slack alerts escape monitor names and URLs.** `<`, `>` and `&` are escaped, so a name such as
  `Shop <!channel>` no longer pings the channel.
- **Non-ASCII keywords match case-insensitively.** A keyword such as `übersicht` now matches
  `ÜBERSICHT`; only ASCII letters were folded before.
- **Detail pages say Never and Ongoing again.** An unchecked monitor showed "Last checked: UTC"
  and an open incident "Resolved: UTC".
- **Edited expectations void an in-flight verdict.** A check still running when the expected
  status or keyword is changed is now discarded, like one whose URL changed, instead of counting
  a failure judged against the old expectation (which could open an incident and alert).
- **Retention no longer corrupts old rollups.** `uptime:prune` cuts raw checks at the start of an
  hour and hourly rollups at the start of a day, so a later rollup run cannot overwrite a complete
  hourly or daily figure with a partly pruned one. Data is kept up to one hour or one day past the
  nominal window.
