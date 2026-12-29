# LogsDash — V1 reference module

A source-only extract of the first-party analytics and reporting module, including the foreground timer, event collection, session cohort filtering, dashboard charts and tables, local-time formatting, and campaign management. Includes synthetic regression tests. No production data, private configuration, credentials, or deployment automation is included.

## Layout
- `public/js/analytics.js`: first-party collection and foreground timing
- `src/Repositories/AnalyticsRepository.php`: SQLite event/session and campaign persistence
- `src/Repositories/LogsReport.php`: filtered reporting, engagement and duration calculations
- `src/Controllers`: host-framework controller integration examples
- `src/Views/admin/logsdash` and `public/css/logsdash.css`: admin UI
- `integration/routes.php`: route registration excerpt
- `src/Core/Database.php`: isolated analytics schema adapter, not the original application's database bootstrap

## Test locally
Requires PHP with PDO SQLite/SQLite JSON functions and Node.js. The tests use in-memory SQLite and synthetic events.

```sh
php tests/logsdash-report.php
node tests/logsdash-clock.cjs
```

## Integrate in an application
The UI and controllers use the host app's routing, Auth, CSRF, Request, View, safe HTML rendering, HTML escaping and shared admin shell. This is a reference module; it is not a complete standalone production web server. Before mounting the routes, provide the framework adapters and protect the admin endpoints. Configure a new dedicated database outside the document root (`LOGSDASH_DB`) and a unique random `LOGSDASH_HASH_KEY` (minimum 32 characters), both via environment variables. Do not copy any existing production database, key, visitor identifiers, or history.

The collected fields are still potentially sensitive. Deploy only after establishing appropriate consent, retention, access control, and review of behavior on the target application. Do not expose dashboard results publicly.
