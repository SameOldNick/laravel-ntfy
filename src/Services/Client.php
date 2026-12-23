<?php

namespace SameOldNick\Ntfy\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Ntfy\Auth\Token;
use Ntfy\Auth\User;
use Ntfy\Message;
use Ntfy\Server;
use SameOldNick\Ntfy\DTOs\MessageWithAttachment;
use Throwable;

class Client
{
    /**
     * @param  Server  $server  Server URI
     * @param  User|Token|null  $auth  Authentication class instance
     * @param  array<string, mixed>|null  $options  HTTP client options
     */
    public function __construct(
        public readonly Server $server,
        public readonly User|Token|null $auth = null,
        public readonly ?array $options = null,
    ) {
        //
    }

    /**
     * Send a message via ntfy.
     *
     * @throws ConnectionException Thrown if the request fails due to a connection error.
     */
    public function send(Message|MessageWithAttachment $message): Response
    {
        return $message instanceof MessageWithAttachment
            ? $this->sendMessageWithAttachment($message)
            : $this->sendMessage($message);
    }

    /**
     * Send a message via ntfy and return the raw HTTP response.
     *
     * @throws ConnectionException Thrown if the request fails due to a connection error.
     */
    public function sendMessage(Message $message): Response
    {
        $client = $this->createHttpClient()->asJson();

        return $client->post($this->server->get(), $message->getData());
    }

    /**
     * Send a message with an attachment via ntfy and return the raw HTTP response.
     *
     * @throws ConnectionException Thrown if the request fails due to a connection error.
     */
    public function sendMessageWithAttachment(MessageWithAttachment $message): Response
    {
        $data = $message->message->getData();

        $topic = (string) ($data['topic'] ?? '');
        unset($data['topic']);

        $headers = $this->messageDataToHeaders($data);

        if ($filename = $this->getAttachmentFilename($message)) {
            $headers['X-Filename'] = $this->encodeHeaderValueAsBase64($filename);
        }

        $client = $this->createHttpClient()
            ->withHeaders($headers)
            ->withBody($this->getAttachmentContent($message), 'application/octet-stream');

        return $client->put(rtrim($this->server->get(), '/').'/'.$topic);
    }

    /**
     * Get the filename to send in the Filename header for an attachment.
     */
    protected function getAttachmentFilename(MessageWithAttachment $message): ?string
    {
        if ($message->filename !== null) {
            return $message->filename;
        }

        if ($message->path !== null) {
            return basename($message->path);
        }

        return null;
    }

    /**
     * Convert ntfy message data into publish headers.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    protected function messageDataToHeaders(array $data): array
    {
        $headers = [];

        $mappings = [
            'message' => 'X-Message',
            'title' => 'X-Title',
            'priority' => 'X-Priority',
            'click' => 'X-Click',
            'icon' => 'X-Icon',
            'delay' => 'X-Delay',
            'email' => 'X-Email',
            'cache' => 'X-Cache',
            'firebase' => 'X-Firebase',
        ];

        foreach ($mappings as $key => $header) {
            if (isset($data[$key]) && $data[$key] !== '') {
                $headers[$header] = $this->encodeHeaderValueAsBase64((string) $data[$key]);
            }
        }

        if (isset($data['tags']) && is_array($data['tags']) && count($data['tags']) > 0) {
            $headers['X-Tags'] = $this->encodeHeaderValueAsBase64(implode(',', $data['tags']));
        }

        if (isset($data['markdown']) && $data['markdown'] === true) {
            $headers['X-Markdown'] = $this->encodeHeaderValueAsBase64('yes');
        }

        if (isset($data['actions']) && is_array($data['actions']) && count($data['actions']) > 0) {
            $encoded = json_encode($data['actions']);

            if ($encoded !== false) {
                $headers['X-Actions'] = $this->encodeHeaderValueAsBase64($encoded);
            }
        }

        return $headers;
    }

    /**
     * Encode a header value as RFC 2047 encoded-word(s) when it cannot be sent as-is.
     * This is necessary for non-ASCII characters (like emojis), newlines and other control characters.
     */
    protected function encodeHeaderValueAsBase64(string $value): string
    {
        if (isset($this->options['encode_headers']) && $this->options['encode_headers'] === false) {
            return $value;
        }

        if (preg_match('/[^\x20-\x7E]|=\?/', $value) !== 1) {
            return $value;
        }

        // RFC 2047 limits each encoded-word to 75 characters, so at most 45 raw bytes
        // can be encoded per word; longer values are split on character boundaries.
        $chunks = [];
        $current = '';

        foreach (mb_str_split($value, 1, 'UTF-8') as $char) {
            if (strlen($current) + strlen($char) > 45) {
                $chunks[] = $current;
                $current = '';
            }

            $current .= $char;
        }

        $chunks[] = $current;

        return implode(' ', array_map(
            fn (string $chunk): string => '=?UTF-8?B?'.base64_encode($chunk).'?=',
            $chunks,
        ));
    }

    /**
     * Get the content of the attachment for a MessageWithAttachment.
     *
     * @throws InvalidArgumentException if neither content nor path is set.
     */
    protected function getAttachmentContent(MessageWithAttachment $message): string
    {
        if ($message->content !== null) {
            return $message->content;
        }

        if ($message->path !== null) {
            $content = Storage::disk($message->disk)->get($message->path);

            if (! is_string($content)) {
                throw new InvalidArgumentException(sprintf(
                    'Attachment file [%s] could not be read from disk [%s].',
                    $message->path,
                    (string) ($message->disk ?? config('filesystems.default', 'default')),
                ));
            }

            return $content;
        }

        throw new InvalidArgumentException('MessageWithAttachment must have either content or path set.');
    }

    /**
     * Create the HTTP client with appropriate authentication if configured.
     */
    protected function createHttpClient(): PendingRequest
    {
        $httpClient = Http::createPendingRequest()
            ->acceptJson()
            ->maxRedirects(0);

        $options = $this->options ?? [];

        $timeout = $this->normalizeTimeout($options['timeout'] ?? 10);

        if ($timeout !== null) {
            $httpClient = $httpClient->timeout($timeout);
        }

        $connectTimeout = $this->normalizeTimeout($options['connect_timeout'] ?? 5);

        if ($connectTimeout !== null) {
            $httpClient = $httpClient->connectTimeout($connectTimeout);
        }

        $retry = $options['retry'] ?? null;

        if (is_array($retry) && ($retry['enabled'] ?? false)) {
            $httpClient = $httpClient->retry(
                max(1, (int) ($retry['max_attempts'] ?? 3)),
                max(0, (int) ($retry['delay'] ?? 0)),
                fn (Throwable $exception): bool => $this->shouldRetry($exception),
                throw: false,
            );
        }

        if (isset($options['verify_ssl']) && $options['verify_ssl'] === false) {
            $httpClient = $httpClient->withoutVerifying();
        }

        $guzzleOptions = $options['options'] ?? null;

        if (is_array($guzzleOptions) && $guzzleOptions !== []) {
            $httpClient = $httpClient->withOptions($guzzleOptions);
        }

        if ($this->auth) {
            if ($this->auth instanceof User) {
                $httpClient = $httpClient->withBasicAuth(
                    $this->auth->getUsername(),
                    $this->auth->getPassword(),
                );
            } elseif ($this->auth instanceof Token) {
                $httpClient = $httpClient->withToken(
                    $this->auth->getToken(),
                );
            }
        }

        return $httpClient;
    }

    /**
     * Normalize a timeout option, returning null when no timeout should be applied.
     */
    protected function normalizeTimeout(mixed $value): int|float|null
    {
        if (! is_numeric($value)) {
            return null;
        }

        $timeout = (float) $value;

        if ($timeout <= 0) {
            return null;
        }

        return $timeout === (float) (int) $timeout ? (int) $timeout : $timeout;
    }

    /**
     * Determine whether a failed request should be retried.
     */
    protected function shouldRetry(Throwable $exception): bool
    {
        if ($exception instanceof ConnectionException) {
            return true;
        }

        if ($exception instanceof RequestException) {
            $status = $exception->response->status();

            return $status === 429 || $status >= 500;
        }

        return false;
    }
}
