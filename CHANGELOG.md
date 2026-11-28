# Changelog

All notable changes to this package are listed here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the package uses [Semantic Versioning](https://semver.org/).

## [0.2.0] - 2026-11-26

### Added

- Every send declares quota support with the header `AutoHeal-Quota-Aware: 1`. When AutoHeal answers that the organization's monthly event quota is reached (`telemetry_quota_exceeded_429`), the SDK holds back exceptions, error logs and deployments until the reset time it was given, and counts them as dropped. Heartbeats and health checks keep being sent.
- The hold is shared through the application cache under `autoheal:quota_held_until`, so queued jobs and console commands hold back the same events. It logs one warning on the application's log.
- `autoheal:test` and `autoheal:deploy` say when the quota resets and that heartbeats and health checks are still accepted. `autoheal:heartbeat` and `autoheal:health` send as usual during a hold.

### Changed

- A quota answer does not pause sending, so heartbeats and health checks are never stopped by it, and a queued batch the quota refused is not retried.

## [0.1.0] - 2026-11-13

The first release.

### Added

- Reports exceptions and error logs from a Laravel 11, 12 or 13 application on PHP 8.3 or later, as schema version 1 events. The SDK stays off until a key and an endpoint are set.
- `autoheal:deploy`, `autoheal:heartbeat` and `autoheal:health` report deployments, heartbeats and health checks, and `autoheal:test` sends a test exception. The `AutoHeal` facade reports the same events from code.
- `autoheal:heartbeat --every=` and `AutoHeal::heartbeat(every: ...)` state how often a heartbeat is expected, from 60 seconds to 7 days, so AutoHeal can notice a missed one.
- Events are buffered, at most 50 per request, job or command, and sent after the response, job or command, over HTTP or through a queued job.
- A pause after a failed send or a refused key, shared through the application cache, with one warning on the application's log. No AutoHeal failure reaches the application.
- Redaction of sensitive keys and secret-looking values before anything is sent, using cases shared with the platform.
- An opt-in cache hook, `POST /autoheal/cache/{cache}`, for the AutoHeal agent's `clear_cache` recovery action. It answers only loopback requests without forwarding headers that carry a token of at least 32 characters, and clears only listed caches: compiled views or one configured cache store.
- A Testbench workbench with a sample route for trying the SDK against a local platform.
- Published under the MIT license, with Composer metadata for Packagist.

[0.2.0]: https://github.com/alimrun/autoheal-laravel-sdk/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/alimrun/autoheal-laravel-sdk/releases/tag/v0.1.0
