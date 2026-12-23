# Laravel Ntfy

`sameoldnick/laravel-ntfy` sends push notifications through an [ntfy](https://ntfy.sh/) server (hosted or self-hosted). It provides a native Laravel notification channel (`ntfy`) and a standalone `Ntfy` service/facade, built on the `ntfy-php-library` (`Ntfy\Message`).

## When to use

- Sending an ntfy notification from a Laravel notification: implement `SameOldNick\Ntfy\Contracts\NtfyNotification` and add `'ntfy'` to `via()`.
- Sending directly from a command, job, or health check: use the `SameOldNick\Ntfy\Facades\Ntfy` facade or inject `SameOldNick\Ntfy\Services\Ntfy`.
- Always compose messages with `SameOldNick\Ntfy\Services\MessageBuilder` instead of constructing `Ntfy\Message` manually.

## Setup

@verbatim
<code-snippet name="Publish config and optional per-user migration" lang="bash">
php artisan vendor:publish --tag=ntfy-config
php artisan vendor:publish --tag=ntfy-migrations && php artisan migrate  # only needed for per-notifiable destinations
</code-snippet>
@endverbatim

- Config file: `config/ntfy.php`. The notification channel is gated by `ntfy.enabled` (`NTFY_ENABLED`); direct `Ntfy` facade/service calls ignore it.
- `ntfy.global` holds the default destination for `ServerInfo::fromConfig()` (`NTFY_SERVER_URL`, `NTFY_DEFAULT_TOPIC`, auth env vars).
- `ntfy.http` holds HTTP options: `timeout`, `connect_timeout`, `verify_ssl`, `retry` (`enabled`, `max_attempts`, `delay`), `encode_headers`, and `options` (raw Guzzle options). Per-destination `ServerInfo::$httpOptions` are merged over these recursively.
- `ntfy.http.encode_headers` (default `true`) RFC 2047 base64-encodes attachment header values that contain non-ASCII or control characters; only disable it for servers that do not decode MIME-encoded headers.

## Destinations

- `SameOldNick\Ntfy\DTOs\ServerInfo` describes a destination (server URL, topic, username/password or token, per-destination HTTP options). Prefer its factories: `fromConfig()`, `fromArray([...])`, `createWithAuth()`, `createWithToken()`, `createWithoutAuth()`.
- Notifiables: either add the `SameOldNick\Ntfy\Concerns\NtfyNotifiable` trait (adds a `ntfyConfiguration()` morph-one relationship backed by `ntfy_configurations`, including a per-configuration `enabled` flag) or define `routeNotificationForNtfy($notification = null)` returning an array or `ServerInfo`.
- The destination's topic always overrides any topic set on the message.

## Sending via a notification

@verbatim
<code-snippet name="Notification with toNtfy" lang="php">
use Illuminate\Notifications\Notification;
use Ntfy\Message;
use SameOldNick\Ntfy\Services\MessageBuilder;

class ServerDownNotification extends Notification
{
    public function via(object $notifiable): array
    {
        return ['ntfy'];
    }

    public function toNtfy(object $notifiable): Message
    {
        return MessageBuilder::make()
            ->title('Server down')
            ->body('The web server is unreachable.')
            ->priority(5)
            ->tags(['warning'])
            ->build();
    }
}
</code-snippet>
@endverbatim

For reusable messages, extend `SameOldNick\Ntfy\Messages\NtfyMessage` (analogous to `Mailable`) and implement `build(): Message|MessageWithAttachment`. `toNtfy()` may return `Message|MessageWithAttachment|NtfyMessage`.

## Sending directly

@verbatim
<code-snippet name="Send with the Ntfy facade" lang="php">
use SameOldNick\Ntfy\DTOs\ServerInfo;
use SameOldNick\Ntfy\Facades\Ntfy;
use SameOldNick\Ntfy\Services\MessageBuilder;

$message = MessageBuilder::make()
    ->title('Server down')
    ->body('The web server is unreachable.')
    ->priority(5)
    ->build();

$server = ServerInfo::createWithToken(
    url: 'https://ntfy.example.com',
    token: 'tk_...',
    topic: 'alerts',
);

$response = Ntfy::send($message, $server); // SameOldNick\Ntfy\DTOs\MessageResponse
$response->id();
</code-snippet>
@endverbatim

## MessageBuilder

- Methods: `topic()`, `title()`, `body()`, `markdown()`, `priority(1-5)`, `tags([...])`, `schedule('10m')`, `click($url)`, `icon($url)`, `email($email)`, `action(Ntfy\Action\Broadcast|Ntfy\Action\Http|Ntfy\Action\View)`, `disableCaching()`, `disableFirebase()`.
- `body()` and `markdown()` are mutually exclusive: the last call wins.
- Attachments: `attachStorage($path, $disk = null, $filename = null)`, `attachContent($content, $filename = null)`, `attachFile($localPath, $filename = null)`, `attachURL($url, $name = '')`. The last attachment call wins; `removeAttachment()` clears it.
- `build()` returns `MessageWithAttachment` when content or a storage/local file is attached (sent as a binary `PUT` with metadata in `X-*` headers), and a plain `Message` otherwise (sent as JSON). `attachURL()` stays a plain `Message` — ntfy fetches the URL server-side.

## Testing

@verbatim
<code-snippet name="Faking the Ntfy facade" lang="php">
use SameOldNick\Ntfy\Facades\Ntfy;

Ntfy::fake();

// ... send notifications or call Ntfy::send() ...

Ntfy::assertSent(fn ($message) => $message->getData()['title'] === 'Server down');
Ntfy::assertSentCount(1);
Ntfy::assertNothingSent();

// Each sent item is a Message or MessageWithAttachment; inspect payloads via ->message->getData().
$sent = Ntfy::sent();
</code-snippet>
@endverbatim

The faked response is a `SameOldNick\Ntfy\DTOs\FakeMessageResponse` with `attachment()` and `getAttachmentContent()` helpers.

## Errors

- Non-2xx responses throw `Ntfy\Exception\EndpointException`; connection failures throw `Ntfy\Exception\NtfyException`; invalid server URLs throw `SameOldNick\Ntfy\Exceptions\InvalidServerUrlException` (extends `NtfyException`).
- In notifications, skipped deliveries (channel disabled, configuration disabled, notification lacks `toNtfy()`, or the route is missing/invalid) are logged as warnings and return `null` without throwing.
