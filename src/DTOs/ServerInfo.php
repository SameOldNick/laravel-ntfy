<?php

namespace SameOldNick\Ntfy\DTOs;

use Illuminate\Support\Str;
use InvalidArgumentException;
use SameOldNick\Ntfy\Enums\AuthMethod;

/**
 * Data Transfer Object for ntfy server information.
 */
class ServerInfo
{
    /**
     * Create a new ServerInfo instance.
     *
     * It's recommended to use the static factory methods.
     *
     * @param  array<string, mixed>|null  $httpOptions
     */
    public function __construct(
        public readonly string $url,
        public readonly ?string $authUsername = null,
        public readonly ?string $authPassword = null,
        public readonly ?string $authToken = null,
        public readonly ?string $topic = null,
        public readonly ?array $httpOptions = null,
    ) {
        //
    }

    /**
     * Check if the server URL is valid.
     */
    public function hasUrl(): bool
    {
        return ! empty($this->url) && Str::isUrl($this->url, ['https', 'http']);
    }

    /**
     * Check if authentication information is provided.
     */
    public function hasAuth(): bool
    {
        return ! empty($this->authUsername) || ! empty($this->authPassword) || ! empty($this->authToken);
    }

    /**
     * Get the authentication method based on provided credentials.
     */
    public function getAuthMethod(): AuthMethod
    {
        return match (true) {
            ! empty($this->authUsername) || ! empty($this->authPassword) => AuthMethod::Login,
            ! empty($this->authToken) => AuthMethod::Token,
            default => AuthMethod::None,
        };
    }

    /**
     * Create a ServerInfo instance from configuration.
     *
     * @throws InvalidArgumentException
     */
    public static function fromConfig(): self
    {
        $config = config('ntfy.global', []);

        return self::fromArray(is_array($config) ? $config : []);
    }

    /**
     * Create a ServerInfo instance from an array.
     *
     * @param  array<string, mixed>  $array
     *
     * @throws InvalidArgumentException
     */
    public static function fromArray(array $array): self
    {
        self::validateArray($array);

        return new self(
            url: is_string($array['server_url'] ?? null) ? $array['server_url'] : '',
            authUsername: $array['auth_username'] ?? null,
            authPassword: $array['auth_password'] ?? null,
            authToken: $array['auth_token'] ?? null,
            topic: $array['topic'] ?? null,
            httpOptions: $array['http'] ?? null,
        );
    }

    /**
     * Validate the provided array for required keys and types.
     *
     * @param  array<string, mixed>  $array
     *
     * @throws InvalidArgumentException Throws if required keys are missing or types are incorrect.
     */
    public static function validateArray(array $array): void
    {
        if (! isset($array['server_url']) || ! is_string($array['server_url'])) {
            throw new InvalidArgumentException('The "server_url" key must be provided and must be a string.');
        }

        if (isset($array['auth_username']) && ! is_string($array['auth_username'])) {
            throw new InvalidArgumentException('The "auth_username" key must be a string if provided.');
        }

        if (isset($array['auth_password']) && ! is_string($array['auth_password'])) {
            throw new InvalidArgumentException('The "auth_password" key must be a string if provided.');
        }

        if (isset($array['auth_token']) && ! is_string($array['auth_token'])) {
            throw new InvalidArgumentException('The "auth_token" key must be a string if provided.');
        }

        if (isset($array['topic']) && ! is_string($array['topic'])) {
            throw new InvalidArgumentException('The "topic" key must be a string if provided.');
        }

        if (isset($array['http']) && ! is_array($array['http'])) {
            throw new InvalidArgumentException('The "http" key must be an array if provided.');
        }
    }

    /**
     * Create ServerInfo with username and password authentication.
     *
     * @param  array<string, mixed>|null  $http
     */
    public static function createWithAuth(string $url, string $username, string $password, ?string $topic = null, ?array $http = null): self
    {
        return new self(
            url: $url,
            authUsername: $username,
            authPassword: $password,
            topic: $topic,
            httpOptions: $http,
        );
    }

    /**
     * Create ServerInfo with token authentication.
     *
     * @param  array<string, mixed>|null  $http
     */
    public static function createWithToken(string $url, string $token, ?string $topic = null, ?array $http = null): self
    {
        return new self(
            url: $url,
            authToken: $token,
            topic: $topic,
            httpOptions: $http,
        );
    }

    /**
     * Create ServerInfo without authentication.
     *
     * @param  array<string, mixed>|null  $http
     */
    public static function createWithoutAuth(string $url, ?string $topic = null, ?array $http = null): self
    {
        return new self(
            url: $url,
            topic: $topic,
            httpOptions: $http,
        );
    }
}
