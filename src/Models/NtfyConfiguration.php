<?php

namespace SameOldNick\Ntfy\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use SameOldNick\Ntfy\DTOs\ServerInfo;
use SameOldNick\Ntfy\Enums\AuthMethod;

/**
 * @property int $id
 * @property bool $enabled
 * @property string $server_url
 * @property string $topic
 * @property string|null $auth_token
 * @property string|null $username
 * @property string|null $password
 * @property-read AuthMethod $auth_method
 */
class NtfyConfiguration extends Model
{
    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'server_url',
        'topic',
        'auth_token',
        'username',
        'password',
        'enabled',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'enabled' => 'boolean',
        'server_url' => 'string',
        'topic' => 'string',
        'auth_token' => 'encrypted',
        'username' => 'encrypted',
        'password' => 'encrypted',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'auth_token',
        'username',
        'password',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var list<string>
     */
    protected $appends = ['auth_method'];

    /**
     * Get the owning notifiable model.
     *
     * @return MorphTo<Model, $this>
     */
    public function notifiable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Get the authentication method based on the presence of credentials.
     *
     * @return Attribute<AuthMethod::Login|AuthMethod::None|AuthMethod::Token, never>
     */
    protected function authMethod(): Attribute
    {
        return Attribute::get(fn (mixed $value, array $attributes): AuthMethod => match (true) {
            ! empty($attributes['username']) || ! empty($attributes['password']) => AuthMethod::Login,
            ! empty($attributes['auth_token']) => AuthMethod::Token,
            default => AuthMethod::None,
        });
    }

    /**
     * Convert the configuration to a ServerInfo DTO.
     */
    public function toServerInfo(): ServerInfo
    {
        return match ($this->auth_method) {
            AuthMethod::Login => ServerInfo::createWithAuth(
                url: $this->server_url,
                topic: $this->topic,
                username: $this->username,
                password: $this->password,
            ),
            AuthMethod::Token => ServerInfo::createWithToken(
                url: $this->server_url,
                topic: $this->topic,
                token: $this->auth_token,
            ),
            default => ServerInfo::createWithoutAuth(
                url: $this->server_url,
                topic: $this->topic,
            ),
        };
    }
}
