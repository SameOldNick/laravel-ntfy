# Repository instructions

## Project overview

`sameoldnick/laravel-ntfy` is a Laravel package (PHP 8.4+, Laravel 11/12/13) that sends ntfy push notifications through a native `ntfy` notification channel and a standalone `Ntfy` service/facade. It wraps `verifiedjoseph/ntfy-php-library` (`Ntfy\Message`, `Ntfy\Server`, `Ntfy\Auth\*`).

- `src/` — package code (`SameOldNick\Ntfy\...`).
- `config/ntfy.php` — package config (`enabled`, `model`, `global`, `http`).
- `database/migrations/` — `ntfy_configurations` table.
- `resources/views/` — reserved for notification view templates (currently empty); `lang/` — translations.
- `resources/boost/guidelines/core.blade.php` — Laravel Boost guidelines for consumers of the package.
- `tests/`, `workbench/` — Pest tests and the Orchestra Testbench app.

## Commands

- Tests: `vendor/bin/pest` (or `composer test`).
- Static analysis: `vendor/bin/phpstan analyse --memory-limit=512M` — the default 128M memory limit crashes the parallel worker.
- Code style: `vendor/bin/pint` (`vendor/bin/pint --test` to check without fixing).

All three should pass for any change.

## Testing

- `tests/Unit/` — `NtfyClientTest`, `MessageBuilderTest`, `NtfyChannelTest`, `MessageResponseTest`, `NtfyConfigurationResolverTest`.
- `tests/Feature/NotificationTest.php` — end-to-end notification routing.
- Tests are class-based (`public function test_*(): void`) extending `Tests\TestCase`; Pest is only the runner.
- HTTP is faked with `Http::fake(...)` and asserted with `Http::assertSent(...)`; `Ntfy::fake()` swaps in `NtfyFake` (`assertSent`, `assertNotSent`, `assertSentCount`, `assertNothingSent`, `sent`).

## Conventions

- `Client` (`src/Services/Client.php`) is the transport layer: plain messages publish as JSON (`POST {server}/`), while `MessageWithAttachment` publishes use a binary `PUT {server}/{topic}` with message data mapped to `X-*` headers.
- Attachment headers are RFC 2047 base64 encoded (`=?UTF-8?B?...?=`) only when the value contains non-ASCII/control characters or a literal `=?`; values are chunked to 45 raw bytes per encoded-word. Disable with the `http.encode_headers` option.
- Transport options come from `Client::$options`, built from `config('ntfy.http')` merged recursively with `ServerInfo::$httpOptions` (see `Services\Ntfy::getHttpOptions()`).
- DTOs in `src/DTOs/` are `final` with readonly promoted properties (`ServerInfo` is the exception: it is extendable and has static factories such as `fromConfig`, `fromArray`, `createWithAuth`, `createWithToken`, `createWithoutAuth`).
- `MessageBuilder::build()` returns `Message|MessageWithAttachment`; `attachStorage()`/`attachFile()`/`attachContent()` produce `MessageWithAttachment`, while `attachURL()` leaves a plain `Message`. The last attachment call wins.
- Keep `README.md` (including the environment variable table) and the comments in `config/ntfy.php` in sync with user-facing behavior changes.
- Keep the Boost guideline in `resources/boost/guidelines/core.blade.php` in sync when public APIs change.
