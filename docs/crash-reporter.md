# Crash reports (opt-in preview)

`MyPHP\CrashReporter` is an optional framework service. Local capture and network upload are separately disabled by default. Applications must explain the fields, destination and retention to the person and obtain their consent before enabling upload. The first supported scope is PHP exceptions/fatal errors on desktop and next-launch macOS native `.ips` recovery; other platforms currently only have the generic unclean-exit marker, not native stack collection.

Start after the application identity is set, **before** `App::run()` (so CEF startup is covered):

```php
use MyPHP\{App, CrashReporter, CrashReporterOptions};

App::setName('MyApp');
CrashReporter::start(new CrashReporterOptions(enabled: true)); // local only
```

For optional upload, enable only after consent, with a runtime-provided, write-only ingestion token. Do not embed a server administrator/global API key in a distributed client. The app supplies the token from its own authorized configuration/session; MyPHP does not store it in reports.

<!-- no-test -->
```php
CrashReporter::start(new CrashReporterOptions(
    enabled: true,
    upload: true,
    endpoint: 'https://example.invalid/api/myphp/crash-report',
    token: fn() => $runtimeIssuedCrashToken,
    appGit: $buildCommit,
));
```

For explicit link sharing, configure `shareEndpoint: 'https://example.invalid/api/crash-report'` separately; it does not enable automatic upload or require the private token. After a user confirmation describing the public-link visibility, call `CrashReporter::shareLatest()` inside a fiber. It returns a validated same-origin share link or null. `canShare()` checks whether a local report is available. A private ACK retains one latest sanitized report for sharing; `discardPending()` clears it too. No automatic request to the public endpoint.

Use one `start` call per process. Consent/options are selected for that process; disable on the next launch if consent is revoked. `CrashReporter::pendingCount()` reports the local queue; `discardPending()` deletes queued reports and the retained latest report, not the live run marker; `flush()` retries when the app is running. Automatic upload runs asynchronously when ready (up to eight records per launch), HTTPS only, no redirects, finite timeout, deletes only on a matching successful ACK. A failed upload retains the record for later retry.

## What is captured

| Event | Evidence |
|---|---|
| Uncaught PHP exception | Exception class, stack symbols and line numbers; preserve previous exception handler or nonzero exit |
| PHP fatal error | Fatal type and line, emergency memory reserve; not warnings |
| macOS native crash | On next launch, matching bundle ID, process PID/launch time and capture time in OS `.ips` reports; faulting thread image names, UUIDs, relative offsets and symbols |
| Process killed or no matching OS report | Unclean exit, not asserted to be a native crash |
| Normal PHP shutdown | Remove the live run marker, no crash report |

A per-process locked marker prevents another live instance from being treated as a crash. A native fault cannot run PHP cleanup; the OS releases the lock. The next opted-in launch recovers unlocked markers. OS diagnostic access can be denied or an `.ips` can arrive too late; no permission bypass, report unclean rather than inventing a stack. Crashes before PHP `start` and native crashes after a clean PHP shutdown are outside this first scope. No signal handler attempts PHP, Objective-C, allocation or network access during a native fault.

The private queue lives under `App::path(PathName::Cache) . '/CrashReporter'`, with at most 32 pending report files plus one retained latest acknowledged report, atomic writes, 64 KiB per report, max 32 frames. Reports contain app identity/version/build, optional build Git SHA, MyPHP/CEF/PHP version and OS/kernel/architecture. macOS static bundles include actual framework and CEF versions in Info.plist. No messages, exception arguments, absolute addresses, machine/user names, device unique ID, browsing URLs, logs, cookies, raw `.ips`, file contents or memory dumps are uploaded. Only bounded code symbol/module fields are included. The app can inspect or discard the sanitized local reports. Symbolication from UUID/offset requires matching native dSYMs; automated symbolication is a later milestone.

## Server protocol v1

POST the structured report with `Authorization: Bearer <dedicated write token>`. Payload fields: `schema: 1`, random 32-hex `id`, `app` (name/package/version/build/git/framework/engine/php), `device` (platform/os/arch), `kind` (`native`, `exception`, `fatal`, `unclean`), `code`, `frames` (image/symbol/uuid/offset/line, no paths), `occurredAt` (UTC `YYYY-MM-DD HH:MM:SS`). ACK must be HTTP 2xx with `{ "success": true, "id": "<same id>" }`. Server deduplication by id avoids double counting on retries.

AGC Server provides a dedicated private `/api/myphp/crash-report` endpoint reusing its existing report/group tables and authenticated admin views. It rejects unknown fields, limits size, requires a separately configured ingestion token (default disabled), and excludes these records from legacy public views (authenticated admin detail still works). The explicit share protocol reuses public `/api/crash-report` with `share: true` on the same sanitized schema. It returns `success`, `id: myphp_share_<id>`, `view_url` and `view_path`; the client validates the exact ID/path and uses the configured HTTPS origin. Shared copies are idempotent and visible only via their concrete unguessable link, not public list/groups or legacy view. No private upload or webhook is triggered by this share. Inform users anyone holding the link can view it until retention expiry. No production credential is in the framework or sample. The server's existing short retention applies. Production token provisioning, end-to-end HTTPS/device authorization, macOS permission/real native crash and other platform collectors require actual deployment validation.
