<?php

use SameOldNick\Ntfy\Models\NtfyConfiguration;

return [
    /**
     * Whether ntfy notifications are enabled.
     * This disables/enables the NtfyChannel. The Ntfy service can still be used directly.
     */
    'enabled' => env('NTFY_ENABLED', false),

    'model' => [
        /**
         * The model to use for storing ntfy configurations.
         * It must extend \Illuminate\Database\Eloquent\Model and provide a toServerInfo() method
         * plus an "enabled" flag; the default model provides both.
         */
        'class' => NtfyConfiguration::class,

        /**
         * The morph name to use for the notifiable relationship.
         * It determines the foreign key ("{name}_id") and morph type ("{name}_type") columns.
         */
        'name' => 'notifiable',

        /**
         * The morph type to use for the notifiable relationship.
         * If null, it will use the default morph type.
         */
        'type' => null,

        /**
         * The morph id to use for the notifiable relationship.
         * If null, it will use the default morph id.
         */
        'id' => null,

        /**
         * The morph local key to use for the notifiable relationship.
         * If null, it will use the default local key.
         */
        'local_key' => null,

        /**
         * The default value to use for the notifiable relationship.
         * This can be a boolean, a Closure, a string (class@method), or an array of attributes.
         * A Closure receives the related model and the parent model as its first and second arguments.
         * A class@method string is resolved through the container, so its parameters must be named
         * $related and $parent to receive those models.
         * If an array is provided, it will be used to fill the related model.
         * If false, no default value will be used.
         * If true, the default value will be an empty model instance.
         * If null, a default will not be used, and the relationship will return null if it does not exist.
         */
        'default' => false,
    ],

    /**
     * Global configuration for the Ntfy service.
     * These settings can be pulled using \SameOldNick\Ntfy\DTOs\ServerInfo::fromConfig().
     */
    'global' => [
        'server_url' => env('NTFY_SERVER_URL', 'https://ntfy.sh/'),
        /**
         * Credentials for authenticating with the ntfy server.
         * The method is derived from what is set: username/password use basic auth,
         * a token uses token auth. Leave them empty for unauthenticated requests.
         */
        'auth_username' => env('NTFY_AUTH_USERNAME', ''),
        'auth_password' => env('NTFY_AUTH_PASSWORD', ''),

        'auth_token' => env('NTFY_AUTH_TOKEN', ''),

        /**
         * The topic to use.
         */
        'topic' => env('NTFY_DEFAULT_TOPIC', null),
    ],

    /**
     * HTTP options for the Ntfy Client.
     * These options are merged recursively with any options specified in a ServerInfo object.
     */
    'http' => [
        /**
         * The timeout for HTTP requests in seconds.
         * Set to 0 for no timeout.
         */
        'timeout' => env('NTFY_HTTP_TIMEOUT', 10),

        /**
         * The connection timeout for HTTP requests in seconds.
         * Set to 0 for no timeout.
         */
        'connect_timeout' => env('NTFY_HTTP_CONNECT_TIMEOUT', 10),

        /**
         * Whether to verify SSL certificates.
         * Set to false to disable SSL verification (not recommended).
         */
        'verify_ssl' => env('NTFY_HTTP_VERIFY_SSL', true),

        /**
         * Retry settings for HTTP requests.
         * 'enabled' => Whether to retry transient failures (connection errors, 429, 5xx).
         * 'max_attempts' => Maximum number of attempts, including the first.
         * 'delay' => Delay between retries in milliseconds.
         */
        'retry' => [
            'enabled' => env('NTFY_HTTP_RETRY_ENABLED', true),
            'max_attempts' => env('NTFY_HTTP_RETRY_MAX_ATTEMPTS', 3), // total attempts, including the first
            'delay' => env('NTFY_HTTP_RETRY_DELAY', 100), // in milliseconds
        ],

        /**
         * Whether to encode header values in base64 (RFC 2047).
         * This is necessary for values containing non-ASCII or control characters (like emojis and newlines).
         * Disable only for ntfy servers that do not decode MIME-encoded headers.
         */
        'encode_headers' => env('NTFY_HTTP_ENCODE_HEADERS', true),

        'options' => [
            // Additional Guzzle options can be added here.
        ],
    ],
];
