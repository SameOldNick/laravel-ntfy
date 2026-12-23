# Changelog

All notable changes are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [v3.1.0] - 2026-12-23

### Added

- RFC 2047 header encoding for attachment publishes. Header values (`X-Title`, `X-Message`, `X-Tags`, `X-Actions`, `X-Filename`, etc.) containing non-ASCII characters (e.g. emojis), control characters (e.g. newlines), or a literal `=?` sequence are now sent as `=?UTF-8?B?...?=` encoded-words, so emoji and multi-line titles can be delivered alongside attachments. Plain printable ASCII values are sent unchanged. Values longer than 45 raw bytes are split into multiple adjacent encoded-words on UTF-8 character boundaries to stay within RFC 2047's 75-character limit.
- `ntfy.http.encode_headers` config option (`NTFY_HTTP_ENCODE_HEADERS`, default `true`) to disable header encoding. Only disable it for ntfy servers that do not decode MIME-encoded headers; values containing newlines cannot be sent unencoded in HTTP headers.
- Unit tests covering header encoding, encoded-word splitting, literal `=?` values, and disabling encoding via the option.
- Laravel Boost guidelines (`resources/boost/guidelines/core.blade.php`) that are loaded automatically when consumers run `php artisan boost:install`.
- Repository contributor instructions in `.github/copilot-instructions.md`.

### Changed

- `Client::sendMessageWithAttachment()` now passes the `X-Filename` header through the same header encoder as the other message headers.

## [v3.0.0] - 2026-12-21

### Added

- `SameOldNick\Ntfy\Messages\NtfyMessage` abstract base class for class-based ntfy messages, analogous to Laravel's `Mailable`. Notifications may return an `NtfyMessage` instance from `toNtfy()`; `NtfyChannel` calls `build()` to obtain the `Message` or `MessageWithAttachment`. `NtfyNotification::toNtfy()` now accepts `Message|MessageWithAttachment|NtfyMessage`.

### Changed

- `NtfyChannel::send()` now delegates to `Ntfy::send()` instead of `Ntfy::sendRequest()`, so notification channel deliveries share the service's error contract and response handling. Its return type is now `?MessageResponse` (previously `?Response`), returning `SameOldNick\Ntfy\DTOs\MessageResponse` on success and `null` for skipped deliveries.
- `Ntfy::fake()` now intercepts channel deliveries, recording messages and returning a `FakeMessageResponse` without making real HTTP requests. It also intercepts `Ntfy::sendRequest()`.
- `Ntfy::send()` now retries only transient failures by default: connection errors, `429`, and `5xx` responses. Client errors such as `401`, `403`, and `404` are returned immediately instead of being retried.
- HTTP options are merged recursively, so per-`ServerInfo` options can override individual nested keys without discarding the remaining `ntfy.http` defaults.
- `MessageBuilder::removeAttachment()` now also clears URL attachments, `reset()` clears pending attachments, and the last attachment call wins. Added a fluent `action()` wrapper.
- `NtfyChannel` warning logs now include the notifiable/notification class and notifiable ID instead of serializing whole model instances. Channel enablement reuses an already-loaded `ntfyConfiguration` relation where available.
- The `ntfy_configurations` migration no longer creates a redundant non-unique index alongside the unique morph constraint for new installations.
- `Ntfy::fake()` and channel deliveries are covered by additional tests, and CI now runs Pint and PHPStan checks.

### Fixed

- Notification channel deliveries no longer fail silently. Non-2xx HTTP responses from the ntfy server now throw `Ntfy\Exception\EndpointException` (including ntfy's parsed error payload when the response is JSON), and connection failures throw `Ntfy\Exception\NtfyException` wrapping the underlying `ConnectionException`. Invalid server URLs continue to throw `SameOldNick\Ntfy\Exceptions\InvalidServerUrlException`.
- JSON error responses with content types such as `application/json; charset=utf-8` are now parsed correctly.
- Successful responses with empty or non-JSON bodies return an empty `MessageResponse` instead of throwing a `TypeError`.
- `ServerInfo::fromArray()` and `ServerInfo::fromConfig()` now validate required and optional keys, throwing `InvalidArgumentException` with clear messages for malformed arrays instead of emitting warnings or throwing `TypeError`s. Invalid route arrays returned by `routeNotificationFor()` are still logged and skipped by `NtfyChannel`.
- `MessageBuilder::attachFile()` and storage attachments now throw clear `InvalidArgumentException`s when a file is missing or unreadable.
- Default configuration callbacks now must return an instance of the configured `ntfy.model.class`; unsupported `ntfy.model.default` types fail with `InvalidArgumentException`.
- Fixed the remaining PHPStan errors across the package and updated affected test assertions.

### Upgrade notes

- Callers that obtain the raw `Illuminate\Http\Client\Response` from `NtfyChannel::send()`, or that relied on failed deliveries being silent, must handle exceptions instead. `Notification::send()` and `$notifiable->notify()` now throw `EndpointException`, `NtfyException`, or `InvalidServerUrlException` when delivery fails.
- Subclasses of `NtfyChannel` that override `send()` must update the return type to `?MessageResponse` (`SameOldNick\Ntfy\DTOs\MessageResponse`).
- If you published the config file and customized `ntfy.global.http`, move those values to `ntfy.http`. The duplicate `ntfy.global.http` block has been removed from the package defaults.
- Default configuration callbacks that returned a model other than the configured `ntfy.model.class` are now rejected.
- Non-transient HTTP failures are no longer retried by default; if you need to retry `4xx` responses, configure a custom HTTP client independently.

### AI upgrade prompt

```
Upgrade this repository from sameoldnick/laravel-ntfy 2.x to v3.0.

Switch the `sameoldnick/laravel-ntfy` version constraint to `^3.0`. Update the `sameoldnick/laravel-ntfy` version constraint in `composer.json` and run `composer update` to update `sameoldnick/laravel-ntfy` in `composer.lock`; do not edit files in `vendor/`.

Before editing:
- Read the package's v3 `CHANGELOG.md` upgrade notes; otherwise inspect `git diff v2.3.0..v3.0.0` and the README sections "Handling delivery errors", "Class-based messages", and "Testing".
- After editing run `php artisan config:clear`, Pint, and the relevant tests.

Inspect and update:

1. Classes extending `NtfyChannel` or overriding its methods:
   - `send()` now returns `?SameOldNick\Ntfy\DTOs\MessageResponse`, not `Illuminate\Http\Client\Response`. Callers using `status()`, `json()`, `body()`, or `throw()` must switch to `MessageResponse` accessors (`id()`, `topic()`, `title()`, `message()`, `getResponseData()`, etc.).
   - `toMessage()` now declares a `Message|MessageWithAttachment|null` return type; overrides must match.
   - `send()` now throws:
     * `Ntfy\Exception\EndpointException` for non-2xx HTTP responses;
     * `Ntfy\Exception\NtfyException` wrapping `Illuminate\Http\Client\ConnectionException` for connection failures (previously the raw `ConnectionException` escaped);
     * `SameOldNick\Ntfy\Exceptions\InvalidServerUrlException` for an invalid server URL (it extends `NtfyException`).
     `EndpointException` does not extend `NtfyException`. Update existing catch blocks that catch `ConnectionException` from notification channel paths. Laravel's `NotificationSender` fires `NotificationFailed` and rethrows, so `Notification::send()` / `$notifiable->notify()` calls can now throw.
   - Skipped deliveries still return `null` without throwing: disabled channel, missing `toNtfy()`, or an invalid `routeNotificationFor()` result. Invalid route arrays now log a warning and skip instead of causing a type error.
   - Check custom `ResolvesNtfyConfiguration` bindings and notifiables with a custom `ntfyConfiguration()` method; the channel now prefers the relation method when present.

2. Direct calls to `NtfyChannel::send()` or `Ntfy::sendRequest()`:
   - Update anything expecting a raw `Response` from the channel.
   - Update tests/mocks/spies expecting the channel to call `Ntfy::sendRequest()`; it now calls `Ntfy::send()`. `Ntfy::fake()` now intercepts both `send()` and `sendRequest()`.

3. Call sites relying on failed deliveries being silent:
   - Audit every `notify()` / `Notification::send()` path with the `ntfy` channel, especially loops over recipients or actionable targets and queued jobs.
   - Isolate failures per recipient/target or catch and record them so one ntfy failure does not abort remaining deliveries or cause a job retry to resend deliveries that already succeeded.
   - Preserve existing domain failure logging (e.g. alert log status) where present; ensure the final error message is the one you intend (events and `trackAlert()`-style catchers may both write it).

4. Published config:
   - If `config/ntfy.php` contains `ntfy.global.http`, remove that block and move any customized values into `ntfy.http`. Do not leave both: the old block is still read by `ServerInfo::fromConfig()` and merged over `ntfy.http`, so it would override the new location.
   - No new package migration ships with 3.0. Do not republish package migrations or expect a migration to run.

5. If `ntfy.model.default` is configured:
   - Callbacks and `class@method` handlers must return an instance of the configured `ntfy.model.class` (or `null`/`false`); returning any other `Model` now throws `InvalidArgumentException`.
   - Array callables are no longer treated as callbacks, and unsupported config value types throw `InvalidArgumentException`.

6. `ServerInfo` and `MessageBuilder`:
   - `ServerInfo::fromArray()` / `fromConfig()` now validate input and throw `InvalidArgumentException` on missing/non-string `server_url` or wrong option types. Fix direct callers and tests.
   - `MessageBuilder::attachFile()` throws `InvalidArgumentException` for a missing/unreadable file.
   - `attachURL()` is applied during `build()` and is mutually exclusive with file/content attachments; `reset()` clears attachments.

7. `NtfyNotification` / `toNtfy()`:
   - `toNtfy()` may now return `SameOldNick\Ntfy\Messages\NtfyMessage` in addition to `Message|MessageWithAttachment`. Existing narrower return types remain valid. Direct callers of `toNtfy()` must call `build()` on an `NtfyMessage`.

8. HTTP retry behavior:
   - The client now retries only connection failures, 429, and 5xx; other 4xx responses fail fast. `retry.max_attempts` is the total attempt count (minimum 1). Update tests asserting retry counts or silent 4xx handling.

9. Tests:
   - Update tests affected by throwing behavior, response types, mocks, and config.
   - Add focused regression tests for:
     * an ntfy HTTP error marking the domain failure (e.g. alert log `Failed`);
     * a failing ntfy target being isolated so other recipients/targets still receive deliveries;
     * the app no longer reading `ntfy.global.http`.
```

## [2.3.0] - 2026-11-11

### Added

- `ntfy.model.default` config option, providing a default value for the notifiable relationship when no configuration is stored. It accepts `true` (an empty model instance), an array of attributes, a `Closure`, or a `class@method` string; closures receive the related and parent models as positional arguments, while `class@method` handlers are resolved through the container and must name their parameters `$related` and `$parent`. The default is returned by the `ntfyConfiguration()` relationship and by `NtfyConfigurationResolver::resolveForNotifiable()` (and therefore the `ntfy` notification channel), while a stored configuration always takes precedence.
- Unit tests covering the supported default value types, the precedence of a stored configuration over the default, and routing through the `ntfy` notification channel when no configuration is stored.

### Changed

- The per-notifiable `enabled` check of the `ntfy` channel now also applies to a configured default, so a default with `enabled` set to `false` skips delivery for notifiables without a stored configuration. Defaults without the flag (or with it set to `true`) are treated as enabled.

### Notes

- Closures cannot be serialized by `php artisan config:cache`. Use an array or a `class@method` string for `ntfy.model.default` when the configuration is cached.

## [2.2.0] - 2026-11-10

### Added

- `ntfy.model.class`, `ntfy.model.name`, `ntfy.model.type`, `ntfy.model.id`, and `ntfy.model.local_key` config options, so the configuration model used by `NtfyNotifiable` can be replaced. A custom model must extend `Illuminate\Database\Eloquent\Model` and provide a `toServerInfo()` method plus an `enabled` flag.
- `ResolvesNtfyConfiguration` contract and `NtfyConfigurationResolver` service, bound in the container, for resolving the configuration model and the notifiable relationship. The resolver throws an `InvalidArgumentException` when the configured model class is not an Eloquent model.
- `enabled` flag on the `ntfy_configurations` table, allowing ntfy to be disabled per notifiable. The column is added by the new `add_enabled_to_ntfy_configurations_table` migration and defaults to `true`, so existing rows stay enabled (see [Upgrade notes](#upgrade-notes)).
- `enabled` attribute on `NtfyConfiguration`; it is mass assignable and cast to a boolean.
- Unit tests covering the configuration resolver, the configurable model class, and the per-notifiable `enabled` flag.

### Changed

- `NtfyChannel::isEnabled()` accepts an optional notifiable and now also honours the `enabled` flag of its stored configuration. Notifiables without an Eloquent configuration (and notifiables without a stored configuration) are still gated by the channel-level `ntfy.enabled` option only.
- The `NtfyNotifiable` trait resolves its relationship through the container instead of using `NtfyConfiguration` directly.

### Fixed

- Passing a notifiable that is not an Eloquent model to `NtfyChannel::send()` no longer throws an `InvalidArgumentException`; the channel-level setting remains the only gate for those notifiables.

### Upgrade notes

- Publish and run the package migrations again to add the `enabled` column to the `ntfy_configurations` table:

  ```bash
  php artisan vendor:publish --tag=ntfy-migrations
  php artisan migrate
  ```

  Delivery is unaffected until then (rows without an `enabled` value are treated as enabled), but the per-notifiable flag cannot be used before the column exists. Existing rows are migrated as enabled.

- Subclasses of `NtfyChannel` that override `isEnabled()` must accept the new optional argument: `isEnabled(?object $notifiable = null): bool`.

## [2.1.0] - 2026-10-02

### Added

- `AuthMethod` enum (`Login`, `Token`, `None`) describing how a server authenticates requests.
- `ServerInfo::getAuthMethod()` to resolve the authentication method from the configured credentials.
- `ServerInfo::hasAuth()` to check whether any authentication information is present.
- `ServerInfo::hasUrl()` to validate that the server URL is a supported HTTP(S) URL.
- `ServerInfo::fromArray()` now accepts an optional `auth_method` key (an `AuthMethod` case or its string value), which is ignored because the method is derived from the credentials that are present.
- `InvalidServerUrlException`, thrown when a server URL is not a valid HTTP(S) URL; it extends `Ntfy\Exception\NtfyException`, so existing catch blocks continue to work.
- Unit tests covering `ServerInfo` construction (config, array, and factory methods), URL validation, and authentication detection.

### Changed

- `Ntfy::createClient()` now uses `ServerInfo::getAuthMethod()` instead of inlining credential checks.
- `NtfyConfiguration::auth_method` now returns an `AuthMethod` enum case instead of a string; the JSON form still serializes to the backed string value for API consumers.
- Authentication checks treat empty-string credentials as unset, so blank config values no longer select an authentication method.

### Fixed

- `Client` no longer sends empty `X-Tags` or `X-Actions` headers when the corresponding arrays are empty.

## [2.0.0] - 2026-08-30

### Added

- Attachment support via `MessageBuilder`: `attachStorage()`, `attachFile()`, `attachContent()`, and `removeAttachment()` methods.
- `MessageWithAttachment` DTO; `MessageBuilder::build()` now returns `Message|MessageWithAttachment` when an attachment is present.
- Binary publish (HTTP `PUT`) support in `Client` for sending attachments as the request body with the appropriate ntfy headers.
- `FakeMessageResponse` DTO with `attachment()` and `getAttachmentContent()` accessors; `NtfyFake` now records attachment details for test assertions.
- Composer `artisan` script for running Testbench commands.

### Changed

- **Breaking:** renamed `MessageBuilder::attach()` to `attachURL()` to align with the underlying `Ntfy\Message` method.
- `NtfyChannel`, `NtfyNotification`, `Ntfy` service, and `Client` now accept `Message|MessageWithAttachment`.
- Added type hints to the `MessageBuilder::__call()` method parameters.

### Fixed

- `NtfyNotifiable::resolveNtfyRoute()` now passes the notifiable instance to the default callback when no ntfy configuration is found.

## [1.0.0] - 2026-08-26

### Added

- Native Laravel notification channel (`NtfyChannel`) for sending ntfy push notifications via `Notification`/`Notifiable`.
- Standalone `Ntfy` service and `Ntfy` facade for sending messages directly without a notifiable.
- `NtfyNotifiable` trait with a morph-one `ntfyConfiguration()` relationship for per-user destination resolution.
- `NtfyConfiguration` model and migration for storing per-user ntfy destinations (server, topic, credentials).
- `NtfyNotification` contract for defining ntfy message payloads.
- `MessageBuilder` for fluently constructing ntfy messages (title, body, priority, tags, actions, etc.).
- `MessageResponse` and `ServerInfo` DTOs for handling ntfy API responses.
- HTTP client with configurable server URL, authentication (basic/token), timeouts, SSL verification, and retry support.
- `NtfyFake` for testing notifications without hitting a real ntfy server.
- Configurable `config/ntfy.php` with environment-variable-driven defaults.
- English translations (`lang/en/messages.php`).
- Comprehensive Pest test suite (unit and feature) with PHPStan and Pint configured.
