<?php

namespace SameOldNick\Ntfy\Tests\Unit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Http;
use Mockery;
use Mockery\MockInterface;
use Ntfy\Exception\EndpointException;
use Ntfy\Exception\NtfyException;
use Ntfy\Message;
use Ntfy\Server;
use SameOldNick\Ntfy\Channels\NtfyChannel;
use SameOldNick\Ntfy\Concerns\NtfyNotifiable;
use SameOldNick\Ntfy\Contracts\NtfyNotification;
use SameOldNick\Ntfy\DTOs\FakeMessageResponse;
use SameOldNick\Ntfy\DTOs\MessageResponse;
use SameOldNick\Ntfy\DTOs\MessageWithAttachment;
use SameOldNick\Ntfy\DTOs\ServerInfo;
use SameOldNick\Ntfy\Exceptions\InvalidServerUrlException;
use SameOldNick\Ntfy\Facades\Ntfy as NtfyFacade;
use SameOldNick\Ntfy\Messages\NtfyMessage;
use SameOldNick\Ntfy\Models\NtfyConfiguration;
use SameOldNick\Ntfy\Services\Client;
use SameOldNick\Ntfy\Services\MessageBuilder;
use SameOldNick\Ntfy\Services\Ntfy;
use SameOldNick\Ntfy\Tests\TestCase;
use Workbench\App\Models\User;

class NtfyChannelTest extends TestCase
{
    protected NtfyChannel $channel;

    protected MockInterface|Ntfy $ntfyMock;

    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->ntfyMock = Mockery::mock(Ntfy::class)->makePartial();
        $this->ntfyMock->shouldReceive('isChannelEnabled')
            ->andReturnUsing(fn (): bool => (bool) config('ntfy.enabled', false));
        $this->channel = new NtfyChannel($this->ntfyMock);
    }

    /**
     * Test channel is disabled when not configured.
     */
    public function test_channel_is_disabled_when_not_configured(): void
    {
        config(['ntfy.enabled' => false]);

        $channel = new NtfyChannel($this->app->make(Ntfy::class));

        $this->assertFalse($channel->isEnabled());
    }

    /**
     * Test channel is enabled when configured.
     */
    public function test_channel_is_enabled_when_configured(): void
    {
        config(['ntfy.enabled' => true]);

        $channel = new NtfyChannel($this->app->make(Ntfy::class));

        $this->assertTrue($channel->isEnabled());
    }

    /**
     * Test channel sends notification when enabled.
     */
    public function test_channel_sends_notification_when_enabled(): void
    {
        config(['ntfy.enabled' => true]);

        $notifiable = new class
        {
            public function routeNotificationFor($channel, $notification)
            {
                return ServerInfo::createWithoutAuth(
                    url: 'https://ntfy.sh/',
                    topic: 'test-topic',
                );
            }
        };

        $notification = new class extends Notification implements NtfyNotification
        {
            public function toNtfy(object $notifiable): Message
            {
                $message = new Message;
                $message->topic('test-topic');
                $message->title('Test');
                $message->body('Test message');

                return $message;
            }
        };

        $response = new Response(Http::response([
            'id' => 'msg-123',
            'topic' => 'test-topic',
        ])->wait());

        $this->ntfyMock
            ->shouldReceive('sendRequest')
            ->once()
            ->andReturn($response);

        $this->channel->send($notifiable, $notification);
    }

    /**
     * Test channel skips sending when disabled.
     */
    public function test_channel_skips_sending_when_disabled(): void
    {
        config(['ntfy.enabled' => false]);

        $notifiable = new class {};

        $notification = new class extends Notification implements NtfyNotification
        {
            public function toNtfy(object $notifiable): Message
            {
                return new Message;
            }
        };

        $this->ntfyMock
            ->shouldNotReceive('send');

        $this->assertNull($this->channel->send($notifiable, $notification));
    }

    /**
     * Test channel sets topic from notifiable routing.
     */
    public function test_channel_sets_topic_from_notifiable_routing(): void
    {
        config(['ntfy.enabled' => true]);

        $notifiable = new class
        {
            public function routeNotificationFor($channel, $notification)
            {
                return ServerInfo::createWithoutAuth(
                    url: 'https://ntfy.sh/',
                    topic: 'custom-topic-from-notifiable',
                );
            }
        };

        $notification = new class extends Notification implements NtfyNotification
        {
            public function toNtfy(object $notifiable): Message
            {
                $message = new Message;
                $message->title('Test');

                return $message;
            }
        };

        $response = new Response(Http::response(['id' => 'msg-456'])->wait());

        $this->ntfyMock
            ->shouldReceive('createClient')
            ->once()
            ->with(Mockery::on(function ($serverInfo) {
                return $serverInfo instanceof ServerInfo &&
                       $serverInfo->url === 'https://ntfy.sh/' &&
                       $serverInfo->topic === 'custom-topic-from-notifiable';
            }))
            ->andReturn(
                Mockery::mock(new Client(new Server('https://ntfy.sh/')))
                    ->makePartial()
                    ->shouldReceive('send')
                    ->once()
                    ->with(Mockery::on(function ($message) {
                        return $message instanceof Message &&
                               $message->getData()['title'] === 'Test' &&
                               $message->getData()['topic'] === 'custom-topic-from-notifiable';
                    }))
                    ->andReturn($response)
                    ->getMock(),
            );

        $actualResponse = $this->channel->send($notifiable, $notification);

        $this->assertInstanceOf(MessageResponse::class, $actualResponse);
        $this->assertEquals('msg-456', $actualResponse->id());
    }

    /**
     * Test channel attaches content.
     */
    public function test_channel_attaches_content(): void
    {
        config(['ntfy.enabled' => true]);

        $notifiable = new class
        {
            public function routeNotificationFor($channel, $notification)
            {
                return ServerInfo::createWithoutAuth(
                    url: 'https://ntfy.sh/',
                    topic: 'custom-topic-from-notifiable',
                );
            }
        };

        $notification = new class extends Notification implements NtfyNotification
        {
            public function toNtfy(object $notifiable): Message|MessageWithAttachment
            {
                return MessageBuilder::make()
                    ->title('Test')
                    ->attachContent('Sample attachment content')
                    ->build();
            }
        };

        $response = new Response(Http::response(['id' => 'msg-456'])->wait());

        $this->ntfyMock
            ->shouldReceive('createClient')
            ->once()
            ->with(Mockery::on(function ($serverInfo) {
                return $serverInfo instanceof ServerInfo &&
                       $serverInfo->url === 'https://ntfy.sh/' &&
                       $serverInfo->topic === 'custom-topic-from-notifiable';
            }))
            ->andReturn(
                Mockery::mock(new Client(new Server('https://ntfy.sh/')))
                    ->makePartial()
                    ->shouldReceive('send')
                    ->once()
                    ->with(Mockery::on(function ($message) {
                        return $message instanceof MessageWithAttachment &&
                               $message->message->getData()['title'] === 'Test' &&
                               $message->message->getData()['topic'] === 'custom-topic-from-notifiable' &&
                               $message->content === 'Sample attachment content';
                    }))
                    ->andReturn($response)
                    ->getMock(),
            );

        $actualResponse = $this->channel->send($notifiable, $notification);

        $this->assertInstanceOf(MessageResponse::class, $actualResponse);
        $this->assertEquals('msg-456', $actualResponse->id());
    }

    /**
     * Test channel attaches storage file.
     */
    public function test_channel_attaches_storage_file(): void
    {
        config(['ntfy.enabled' => true]);

        $notifiable = new class
        {
            public function routeNotificationFor($channel, $notification)
            {
                return ServerInfo::createWithoutAuth(
                    url: 'https://ntfy.sh/',
                    topic: 'custom-topic-from-notifiable',
                );
            }
        };

        $notification = new class extends Notification implements NtfyNotification
        {
            public function toNtfy(object $notifiable): Message|MessageWithAttachment
            {
                return MessageBuilder::make()
                    ->title('Test')
                    ->attachStorage('test-attachment.txt', 'local')
                    ->build();
            }
        };

        $response = new Response(Http::response(['id' => 'msg-456'])->wait());

        $this->ntfyMock
            ->shouldReceive('createClient')
            ->once()
            ->with(Mockery::on(function ($serverInfo) {
                return $serverInfo instanceof ServerInfo &&
                       $serverInfo->url === 'https://ntfy.sh/' &&
                       $serverInfo->topic === 'custom-topic-from-notifiable';
            }))
            ->andReturn(
                Mockery::mock(new Client(new Server('https://ntfy.sh/')))
                    ->makePartial()
                    ->shouldReceive('send')
                    ->once()
                    ->with(Mockery::on(function ($message) {
                        return $message instanceof MessageWithAttachment &&
                               $message->message->getData()['title'] === 'Test' &&
                               $message->message->getData()['topic'] === 'custom-topic-from-notifiable' &&
                               $message->path === 'test-attachment.txt' &&
                               $message->disk === 'local';
                    }))
                    ->andReturn($response)
                    ->getMock(),
            );

        $actualResponse = $this->channel->send($notifiable, $notification);

        $this->assertInstanceOf(MessageResponse::class, $actualResponse);
        $this->assertEquals('msg-456', $actualResponse->id());
    }

    /**
     * Test channel sets server info from notifiable routing.
     */
    public function test_channel_sets_server_info_from_notifiable_routing(): void
    {
        config(['ntfy.enabled' => true]);

        $notifiable = new class
        {
            public function routeNotificationFor($channel, $notification)
            {
                return ServerInfo::createWithToken(
                    url: 'https://custom.ntfy.sh/',
                    token: 'custom-token',
                    topic: 'custom-topic',
                );
            }
        };

        $notification = new class extends Notification implements NtfyNotification
        {
            public function toNtfy(object $notifiable): Message
            {
                $message = new Message;
                $message->title('Test');

                return $message;
            }
        };

        $response = new Response(Http::response(['id' => 'msg-456'])->wait());

        $this->ntfyMock
            ->shouldReceive('sendRequest')
            ->once()
            ->passthru();

        $this->ntfyMock
            ->shouldReceive('createClient')
            ->once()
            ->with(Mockery::on(function ($serverInfo) {
                return $serverInfo instanceof ServerInfo &&
                       $serverInfo->url === 'https://custom.ntfy.sh/' &&
                       $serverInfo->authToken === 'custom-token' &&
                       $serverInfo->topic === 'custom-topic';
            }))
            ->andReturn(
                Mockery::mock(Client::class)
                    ->makePartial()
                    ->shouldReceive('send')
                    ->once()
                    ->with(Mockery::on(function ($message) {
                        return $message instanceof Message &&
                               $message->getData()['title'] === 'Test' &&
                               $message->getData()['topic'] === 'custom-topic';
                    }))
                    ->andReturn($response)
                    ->getMock(),
            );

        $this->channel->send($notifiable, $notification);
    }

    /**
     * Test channel routes to ntfy notifiable with token auth.
     */
    public function test_channel_routes_to_ntfy_notifable_token(): void
    {
        config(['ntfy.enabled' => true]);

        $notifiable = new class extends Model
        {
            use NtfyNotifiable;

            public function routeNotificationFor($channel, $notification)
            {
                return match ($channel) {
                    'ntfy' => $this->resolveNtfyRoute(),
                    default => null,
                };
            }
        };

        $notifiable->setRelation('ntfyConfiguration', new NtfyConfiguration([
            'server_url' => 'https://custom.ntfy.sh/',
            'auth_token' => 'custom-token',
            'topic' => 'custom-topic',
        ]));

        $notification = new class extends Notification implements NtfyNotification
        {
            public function toNtfy(object $notifiable): Message
            {
                $message = new Message;
                $message->title('Test');

                return $message;
            }
        };

        $response = new Response(Http::response(['id' => 'msg-456'])->wait());

        $this->ntfyMock
            ->shouldReceive('sendRequest')
            ->once()
            ->passthru();

        $this->ntfyMock
            ->shouldReceive('createClient')
            ->once()
            ->with(Mockery::on(function ($serverInfo) {
                return $serverInfo instanceof ServerInfo &&
                       $serverInfo->url === 'https://custom.ntfy.sh/' &&
                       $serverInfo->authToken === 'custom-token' &&
                       $serverInfo->topic === 'custom-topic';
            }))
            ->andReturn(
                Mockery::mock(Client::class)
                    ->makePartial()
                    ->shouldReceive('send')
                    ->once()
                    ->with(Mockery::on(function ($message) {
                        return $message instanceof Message &&
                               $message->getData()['title'] === 'Test' &&
                               $message->getData()['topic'] === 'custom-topic';
                    }))
                    ->andReturn($response)
                    ->getMock(),
            );

        $this->channel->send($notifiable, $notification);
    }

    /**
     * Test channel routes to ntfy notifiable with username and password auth.
     */
    public function test_channel_routes_to_ntfy_notifable_username_password(): void
    {
        config(['ntfy.enabled' => true]);

        $notifiable = new class extends Model
        {
            use NtfyNotifiable;

            public function routeNotificationFor($channel, $notification)
            {
                return match ($channel) {
                    'ntfy' => $this->resolveNtfyRoute(),
                    default => null,
                };
            }
        };

        $notifiable->setRelation('ntfyConfiguration', new NtfyConfiguration([
            'server_url' => 'https://custom.ntfy.sh/',
            'username' => 'custom-username',
            'password' => 'custom-password',
            'topic' => 'custom-topic',
        ]));

        $notification = new class extends Notification implements NtfyNotification
        {
            public function toNtfy(object $notifiable): Message
            {
                $message = new Message;
                $message->title('Test');

                return $message;
            }
        };

        $response = new Response(Http::response(['id' => 'msg-456'])->wait());

        $this->ntfyMock
            ->shouldReceive('sendRequest')
            ->once()
            ->passthru();

        $this->ntfyMock
            ->shouldReceive('createClient')
            ->once()
            ->with(Mockery::on(function ($serverInfo) {
                return $serverInfo instanceof ServerInfo &&
                       $serverInfo->url === 'https://custom.ntfy.sh/' &&
                       $serverInfo->authUsername === 'custom-username' &&
                       $serverInfo->authPassword === 'custom-password' &&
                       $serverInfo->topic === 'custom-topic';
            }))
            ->andReturn(
                Mockery::mock(Client::class)
                    ->makePartial()
                    ->shouldReceive('send')
                    ->once()
                    ->with(Mockery::on(function ($message) {
                        return $message instanceof Message &&
                               $message->getData()['title'] === 'Test' &&
                               $message->getData()['topic'] === 'custom-topic';
                    }))
                    ->andReturn($response)
                    ->getMock(),
            );

        $this->channel->send($notifiable, $notification);
    }

    /**
     * Test channel routes to ntfy notifiable with default value array.
     */
    public function test_channel_routes_to_ntfy_notifable_default_value_array(): void
    {
        config(['ntfy.enabled' => true]);

        $notifiable = new class extends Model
        {
            use NtfyNotifiable;

            public function routeNotificationFor($channel, $notification)
            {
                return match ($channel) {
                    'ntfy' => $this->resolveNtfyRoute([
                        'server_url' => 'https://custom.ntfy.sh/',
                        'auth_username' => 'custom-username',
                        'auth_password' => 'custom-password',
                        'topic' => 'custom-topic',
                    ]),
                    default => null,
                };
            }
        };

        $notification = new class extends Notification implements NtfyNotification
        {
            public function toNtfy(object $notifiable): Message
            {
                $message = new Message;
                $message->title('Test');

                return $message;
            }
        };

        $response = new Response(Http::response(['id' => 'msg-456'])->wait());

        $this->ntfyMock
            ->shouldReceive('sendRequest')
            ->once()
            ->passthru();

        $this->ntfyMock
            ->shouldReceive('createClient')
            ->once()
            ->with(Mockery::on(function ($serverInfo) {
                return $serverInfo instanceof ServerInfo &&
                       $serverInfo->url === 'https://custom.ntfy.sh/' &&
                       $serverInfo->authUsername === 'custom-username' &&
                       $serverInfo->authPassword === 'custom-password' &&
                       $serverInfo->topic === 'custom-topic';
            }))
            ->andReturn(
                Mockery::mock(Client::class)
                    ->makePartial()
                    ->shouldReceive('send')
                    ->once()
                    ->with(Mockery::on(function ($message) {
                        return $message instanceof Message &&
                               $message->getData()['title'] === 'Test' &&
                               $message->getData()['topic'] === 'custom-topic';
                    }))
                    ->andReturn($response)
                    ->getMock(),
            );

        $this->channel->send($notifiable, $notification);
    }

    /**
     * Test channel routes to ntfy notifiable with default value callback.
     */
    public function test_channel_routes_to_ntfy_notifable_default_value_callback(): void
    {
        config(['ntfy.enabled' => true]);

        $notifiable = new class extends Model
        {
            use NtfyNotifiable;

            public function routeNotificationFor($channel, $notification)
            {
                return match ($channel) {
                    'ntfy' => $this->resolveNtfyRoute(fn ($notifiable) => [
                        'server_url' => 'https://custom.ntfy.sh/',
                        'auth_username' => $this->getKey(),
                        'auth_password' => 'custom-password',
                        'topic' => 'custom-topic',
                    ]),
                    default => null,
                };
            }
        };

        $notification = new class extends Notification implements NtfyNotification
        {
            public function toNtfy(object $notifiable): Message
            {
                $message = new Message;
                $message->title('Test');

                return $message;
            }
        };

        $response = new Response(Http::response(['id' => 'msg-456'])->wait());

        $this->ntfyMock
            ->shouldReceive('sendRequest')
            ->once()
            ->passthru();

        $this->ntfyMock
            ->shouldReceive('createClient')
            ->once()
            ->with(Mockery::on(function ($serverInfo) use ($notifiable) {
                return $serverInfo instanceof ServerInfo &&
                       $serverInfo->url === 'https://custom.ntfy.sh/' &&
                       $serverInfo->authUsername === $notifiable->getKey() &&
                       $serverInfo->authPassword === 'custom-password' &&
                       $serverInfo->topic === 'custom-topic';
            }))
            ->andReturn(
                Mockery::mock(Client::class)
                    ->makePartial()
                    ->shouldReceive('send')
                    ->once()
                    ->with(Mockery::on(function ($message) {
                        return $message instanceof Message &&
                               $message->getData()['title'] === 'Test' &&
                               $message->getData()['topic'] === 'custom-topic';
                    }))
                    ->andReturn($response)
                    ->getMock(),
            );

        $this->channel->send($notifiable, $notification);
    }

    /**
     * Test channel routes to notifiable with no auth.
     */
    public function test_channel_routes_to_ntfy_notifable_no_auth(): void
    {
        config(['ntfy.enabled' => true]);

        $notifiable = new class extends Model
        {
            use NtfyNotifiable;

            public function routeNotificationFor($channel, $notification)
            {
                return match ($channel) {
                    'ntfy' => $this->resolveNtfyRoute(),
                    default => null,
                };
            }
        };

        $notifiable->setRelation('ntfyConfiguration', new NtfyConfiguration([
            'server_url' => 'https://custom.ntfy.sh/',
            'topic' => 'custom-topic',
        ]));

        $notification = new class extends Notification implements NtfyNotification
        {
            public function toNtfy(object $notifiable): Message
            {
                $message = new Message;
                $message->title('Test');

                return $message;
            }
        };

        $response = new Response(Http::response(['id' => 'msg-456'])->wait());

        $this->ntfyMock
            ->shouldReceive('sendRequest')
            ->once()
            ->passthru();

        $this->ntfyMock
            ->shouldReceive('createClient')
            ->once()
            ->with(Mockery::on(function ($serverInfo) {
                return $serverInfo instanceof ServerInfo &&
                       $serverInfo->url === 'https://custom.ntfy.sh/' &&
                       empty($serverInfo->authUsername) &&
                       empty($serverInfo->authPassword) &&
                       empty($serverInfo->authToken) &&
                       $serverInfo->topic === 'custom-topic';
            }))
            ->andReturn(
                Mockery::mock(Client::class)
                    ->makePartial()
                    ->shouldReceive('send')
                    ->once()
                    ->with(Mockery::on(function ($message) {
                        return $message instanceof Message &&
                               $message->getData()['title'] === 'Test' &&
                               $message->getData()['topic'] === 'custom-topic';
                    }))
                    ->andReturn($response)
                    ->getMock(),
            );

        $this->channel->send($notifiable, $notification);
    }

    /**
     * Test channel uses toNtfy method when available.
     */
    public function test_channel_uses_to_ntfy_method(): void
    {
        config(['ntfy.enabled' => true]);

        $notifiable = new class
        {
            public function routeNotificationFor($channel, $notification)
            {
                return ServerInfo::createWithoutAuth(
                    url: 'https://ntfy.sh/',
                    topic: 'test-topic',
                );
            }
        };

        $notification = new class extends Notification
        {
            public function toNtfy(object $notifiable): Message
            {
                $message = new Message;
                $message->topic('topic-from-method');
                $message->title('Method Title');

                return $message;
            }
        };

        $response = new Response(Http::response(['id' => 'msg-789'])->wait());

        $this->ntfyMock
            ->shouldReceive('sendRequest')
            ->once()
            ->andReturn($response);

        $this->channel->send($notifiable, $notification);
    }

    /**
     * Test channel throws exception when notification is invalid.
     */
    public function test_channel_throws_exception_when_notification_invalid(): void
    {
        config(['ntfy.enabled' => true]);

        $notifiable = new class {};

        $notification = new class extends Notification {};

        $this->ntfyMock
            ->shouldReceive('send')
            ->never();

        $this->assertNull($this->channel->send($notifiable, $notification));
    }

    /**
     * Test channel works with NtfyNotification interface.
     */
    public function test_channel_works_with_ntfy_notification_interface(): void
    {
        config(['ntfy.enabled' => true]);

        $notifiable = new class
        {
            public function routeNotificationFor($channel, $notification)
            {
                return ServerInfo::createWithoutAuth(
                    url: 'https://ntfy.sh/',
                    topic: 'interface-topic',
                );
            }
        };

        $notification = new class extends Notification implements NtfyNotification
        {
            public function toNtfy(object $notifiable): Message
            {
                $message = new Message;
                $message->topic('interface-topic');
                $message->title('Interface Message');

                return $message;
            }
        };

        $response = new Response(Http::response([
            'id' => 'msg-interface',
            'topic' => 'interface-topic',
        ])->wait());

        $this->ntfyMock
            ->shouldReceive('sendRequest')
            ->once()
            ->andReturn($response);

        $this->channel->send($notifiable, $notification);
    }

    /**
     * Test channel handles notifiable without routing method.
     */
    public function test_channel_handles_notifiable_without_routing_method(): void
    {
        config(['ntfy.enabled' => true]);

        $notifiable = new class {};

        $notification = new class extends Notification implements NtfyNotification
        {
            public function toNtfy(object $notifiable): Message
            {
                $message = new Message;
                $message->topic('fallback-topic');
                $message->title('No routing');

                return $message;
            }
        };

        $response = new Response(Http::response(['id' => 'msg-no-routing'])->wait());

        // Won't send because routeNotificationFor doesn't return a ServerInfo instance
        $this->ntfyMock
            ->shouldReceive('send')
            ->never();

        $this->assertNull($this->channel->send($notifiable, $notification));
    }

    /**
     * Test channel sends message with all properties.
     */
    public function test_channel_sends_complete_message(): void
    {
        config(['ntfy.enabled' => true]);

        $notifiable = new class
        {
            public function routeNotificationFor($channel, $notification)
            {
                return ServerInfo::createWithoutAuth(
                    url: 'https://ntfy.sh/',
                    topic: 'events',
                );
            }
        };

        $notification = new class extends Notification implements NtfyNotification
        {
            public function toNtfy(object $notifiable): Message
            {
                $message = new Message;
                $message->topic('internal-topic');
                $message->title('Important Event');
                $message->body('Something happened');
                $message->priority(5);
                $message->tags(['event', 'alert']);

                return $message;
            }
        };

        $response = new Response(Http::response(['id' => 'msg-complete'])->wait());

        $this->ntfyMock
            ->shouldReceive('sendRequest')
            ->once()
            ->passthru();

        $this->ntfyMock
            ->shouldReceive('createClient')
            ->once()
            ->with(Mockery::on(function ($serverInfo) {
                return $serverInfo instanceof ServerInfo &&
                       $serverInfo->url === 'https://ntfy.sh/' &&
                       $serverInfo->topic === 'events';
            }))
            ->andReturn(
                Mockery::mock(Client::class)
                    ->makePartial()
                    ->shouldReceive('send')
                    ->once()
                    ->with(Mockery::on(function ($message) {
                        $data = $message->getData();

                        return $message instanceof Message &&
                               $data['topic'] === 'events' && // Should use routing
                               $data['title'] === 'Important Event' &&
                               $data['message'] === 'Something happened' &&
                               $data['priority'] === 5 &&
                               $data['tags'] === ['event', 'alert'];
                    }))
                    ->andReturn($response)
                    ->getMock(),
            );

        $this->channel->send($notifiable, $notification);
    }

    /**
     * Test channel passes notifiable to toNtfy method.
     */
    public function test_channel_passes_notifiable_to_to_ntfy(): void
    {
        config(['ntfy.enabled' => true]);

        $notifiable = new class
        {
            public $id = 123;

            public function routeNotificationFor($channel, $notification)
            {
                return ServerInfo::createWithoutAuth(
                    url: 'https://ntfy.sh/',
                    topic: 'topic',
                );
            }
        };

        $notification = new class extends Notification implements NtfyNotification
        {
            public function toNtfy(object $notifiable): Message
            {
                $message = new Message;
                $message->topic('notifications');
                $message->body("User {$notifiable->id} triggered notification");

                return $message;
            }
        };

        $response = Http::response([
            'id' => 'msg-user-123',
            'topic' => 'notifications',
            'message' => 'User 123 triggered notification',
        ], 200);

        $this->ntfyMock
            ->shouldReceive('sendRequest')
            ->once()
            ->with(Mockery::on(function ($message) {
                return str_contains($message->getData()['message'], 'User 123');
            }), Mockery::any())
            ->andReturn(new Response($response->wait()));

        $this->channel->send($notifiable, $notification);
    }

    /**
     * Build a notification that sends a simple ntfy message.
     */
    protected function simpleNotification(): Notification
    {
        return new class extends Notification implements NtfyNotification
        {
            public function toNtfy(object $notifiable): Message
            {
                $message = new Message;
                $message->topic('alerts');
                $message->title('Test');

                return $message;
            }
        };
    }

    /**
     * Test channel sends when the notifiable configuration is enabled.
     */
    public function test_channel_sends_when_notifiable_configuration_is_enabled(): void
    {
        config(['ntfy.enabled' => true]);

        $user = User::factory()->create();

        $user->ntfyConfiguration()->create([
            'server_url' => 'https://ntfy.sh/',
            'topic' => 'alerts',
            'enabled' => true,
        ]);

        $this->ntfyMock
            ->shouldReceive('sendRequest')
            ->once()
            ->andReturn(new Response(Http::response(['id' => 'msg-enabled'])->wait()));

        $this->assertTrue($this->channel->isEnabled($user));

        $this->channel->send($user, $this->simpleNotification());
    }

    /**
     * Test channel skips sending when the notifiable configuration is disabled.
     */
    public function test_channel_skips_sending_when_notifiable_configuration_is_disabled(): void
    {
        config(['ntfy.enabled' => true]);

        $user = User::factory()->create();

        $user->ntfyConfiguration()->create([
            'server_url' => 'https://ntfy.sh/',
            'topic' => 'alerts',
            'enabled' => false,
        ]);

        $this->ntfyMock->shouldNotReceive('sendRequest');

        $this->assertFalse($this->channel->isEnabled($user));

        $this->assertNull($this->channel->send($user, $this->simpleNotification()));
    }

    /**
     * Test channel routes to the default configuration when no configuration is stored.
     */
    public function test_channel_routes_to_default_configuration_when_none_is_stored(): void
    {
        config([
            'ntfy.enabled' => true,
            'ntfy.model.default' => [
                'server_url' => 'https://ntfy.example.com/',
                'topic' => 'alerts',
            ],
        ]);

        $user = User::factory()->create();

        $this->ntfyMock
            ->shouldReceive('sendRequest')
            ->once()
            ->with(Mockery::type(Message::class), Mockery::on(function ($serverInfo) {
                return $serverInfo instanceof ServerInfo &&
                       $serverInfo->url === 'https://ntfy.example.com/' &&
                       $serverInfo->topic === 'alerts';
            }))
            ->andReturn(new Response(Http::response(['id' => 'msg-default'])->wait()));

        $this->assertTrue($this->channel->isEnabled($user));

        $this->channel->send($user, $this->simpleNotification());
    }

    /**
     * Test channel still sends for notifiables that route manually without a stored configuration.
     */
    public function test_channel_sends_without_stored_configuration(): void
    {
        config(['ntfy.enabled' => true]);

        $user = User::factory()->create();
        $user->ntfyRoute = [
            'server_url' => 'https://ntfy.sh/',
            'topic' => 'alerts',
        ];

        $this->ntfyMock
            ->shouldReceive('sendRequest')
            ->once()
            ->andReturn(new Response(Http::response(['id' => 'msg-routed'])->wait()));

        $this->assertTrue($this->channel->isEnabled($user));

        $this->channel->send($user, $this->simpleNotification());
    }

    /**
     * Test channel is enabled for notifiables that are not Eloquent models.
     */
    public function test_channel_is_enabled_for_non_model_notifiables(): void
    {
        config(['ntfy.enabled' => true]);

        $this->assertTrue($this->channel->isEnabled(new class {}));
    }

    /**
     * Test channel builds class-based NtfyMessage instances returned from toNtfy.
     */
    public function test_channel_builds_ntfy_message_instance(): void
    {
        Http::fake([
            'https://ntfy.sh/*' => Http::response([
                'id' => 'msg-class-message',
                'topic' => 'alerts',
                'title' => 'Class-based title',
            ], 200, ['Content-Type' => 'application/json']),
        ]);

        $channel = new NtfyChannel(new Ntfy(enabled: true));

        $notification = new class extends Notification implements NtfyNotification
        {
            public function toNtfy(object $notifiable): NtfyMessage
            {
                return new class extends NtfyMessage
                {
                    public function build(): Message
                    {
                        return MessageBuilder::make()
                            ->title('Class-based title')
                            ->body('Class-based body')
                            ->build();
                    }
                };
            }
        };

        $response = $channel->send($this->routedNotifiable(topic: 'alerts'), $notification);

        $this->assertInstanceOf(MessageResponse::class, $response);
        $this->assertSame('msg-class-message', $response->id());
        $this->assertSame('alerts', $response->topic());

        Http::assertSent(function (Request $request): bool {
            $data = $request->data();

            return $data['topic'] === 'alerts'
                && $data['title'] === 'Class-based title'
                && $data['message'] === 'Class-based body';
        });
    }

    /**
     * Test channel builds class-based NtfyMessage instances with attachments.
     */
    public function test_channel_builds_ntfy_message_instance_with_attachment(): void
    {
        Http::fake([
            'https://ntfy.sh/*' => Http::response([
                'id' => 'msg-class-attachment',
                'topic' => 'alerts',
                'title' => 'Attachment title',
            ], 200, ['Content-Type' => 'application/json']),
        ]);

        $channel = new NtfyChannel(new Ntfy(enabled: true));

        $notification = new class extends Notification implements NtfyNotification
        {
            public function toNtfy(object $notifiable): NtfyMessage
            {
                return new class extends NtfyMessage
                {
                    public function build(): MessageWithAttachment
                    {
                        return MessageBuilder::make()
                            ->title('Attachment title')
                            ->attachContent('Class-based attachment', 'report.txt')
                            ->build();
                    }
                };
            }
        };

        $response = $channel->send($this->routedNotifiable(topic: 'alerts'), $notification);

        $this->assertInstanceOf(MessageResponse::class, $response);
        $this->assertSame('msg-class-attachment', $response->id());
        $this->assertSame('alerts', $response->topic());

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'PUT'
                && $request->url() === 'https://ntfy.sh/alerts'
                && $request->hasHeader('X-Title', 'Attachment title')
                && $request->hasHeader('X-Filename', 'report.txt')
                && $request->body() === 'Class-based attachment';
        });
    }

    /**
     * Test channel skips a route array that cannot be converted to server info.
     */
    public function test_channel_returns_null_when_routing_array_is_invalid(): void
    {
        Http::fake();

        $notifiable = new class
        {
            public function routeNotificationFor($channel, $notification)
            {
                return ['topic' => 'alerts'];
            }
        };

        $channel = new NtfyChannel(new Ntfy(enabled: true));

        $this->assertNull($channel->send($notifiable, $this->simpleNotification()));
        Http::assertNothingSent();
    }

    /**
     * Test channel returns a MessageResponse on success.
     */
    public function test_channel_returns_message_response_on_success(): void
    {
        Http::fake([
            'https://ntfy.sh/*' => Http::response([
                'id' => 'msg-success',
                'topic' => 'alerts',
                'title' => 'Test',
                'time' => 1700000000,
            ], 200, ['Content-Type' => 'application/json']),
        ]);

        $channel = new NtfyChannel(new Ntfy(enabled: true));

        $response = $channel->send($this->routedNotifiable(), $this->simpleNotification());

        $this->assertInstanceOf(MessageResponse::class, $response);
        $this->assertSame('msg-success', $response->id());
        $this->assertSame('alerts', $response->topic());
        $this->assertSame('Test', $response->title());
    }

    /**
     * Test channel throws EndpointException on a JSON HTTP error response.
     */
    public function test_channel_throws_endpoint_exception_on_json_error_response(): void
    {
        Http::fake([
            'https://ntfy.sh/*' => Http::response([
                'error' => 'invalid access token',
                'code' => 40101,
                'http' => 401,
            ], 401, ['Content-Type' => 'application/json']),
        ]);

        $channel = new NtfyChannel(new Ntfy(enabled: true));

        $this->expectException(EndpointException::class);
        $this->expectExceptionMessage('Request error: invalid access token (error code: 40101, http status: 401)');

        $channel->send($this->routedNotifiable(), $this->simpleNotification());
    }

    /**
     * Test channel parses JSON error responses with a charset content type.
     */
    public function test_channel_parses_json_error_response_with_charset_content_type(): void
    {
        Http::fake([
            'https://ntfy.sh/*' => Http::response([
                'error' => 'rate limit exceeded',
                'code' => 42901,
                'http' => 429,
            ], 429, ['Content-Type' => 'application/json; charset=utf-8']),
        ]);

        $channel = new NtfyChannel(new Ntfy(enabled: true));

        $this->expectException(EndpointException::class);
        $this->expectExceptionMessage('Request error: rate limit exceeded (error code: 42901, http status: 429)');

        $channel->send($this->routedNotifiable(), $this->simpleNotification());
    }

    /**
     * Test channel throws EndpointException on a non-JSON HTTP error response.
     */
    public function test_channel_throws_endpoint_exception_on_non_json_error_response(): void
    {
        Http::fake([
            'https://ntfy.sh/*' => Http::response('Internal Server Error', 500, ['Content-Type' => 'text/plain']),
        ]);

        $channel = new NtfyChannel(new Ntfy(enabled: true));

        $this->expectException(EndpointException::class);

        $channel->send($this->routedNotifiable(), $this->simpleNotification());
    }

    /**
     * Test channel throws NtfyException wrapping a ConnectionException on connection failure.
     */
    public function test_channel_throws_ntfy_exception_on_connection_failure(): void
    {
        Http::fake(function (): never {
            throw new ConnectionException('Connection failed');
        });

        $channel = new NtfyChannel(new Ntfy(enabled: true));

        try {
            $channel->send($this->routedNotifiable(), $this->simpleNotification());
            $this->fail('Expected NtfyException was not thrown.');
        } catch (NtfyException $e) {
            $this->assertInstanceOf(ConnectionException::class, $e->getPrevious());
            $this->assertStringContainsString('Connection failed', $e->getMessage());
        }
    }

    /**
     * Test channel throws InvalidServerUrlException for an invalid server URL.
     */
    public function test_channel_throws_invalid_server_url_exception(): void
    {
        Http::fake();

        $channel = new NtfyChannel(new Ntfy(enabled: true));

        $this->expectException(InvalidServerUrlException::class);

        $channel->send($this->routedNotifiable('not-a-valid-url'), $this->simpleNotification());
    }

    /**
     * Test channel returns null when routeNotificationFor returns an invalid value.
     */
    public function test_channel_returns_null_when_routing_is_invalid(): void
    {
        $notifiable = new class
        {
            public function routeNotificationFor($channel, $notification)
            {
                return 'not-server-info';
            }
        };

        $channel = new NtfyChannel(new Ntfy(enabled: true));

        $this->assertNull($channel->send($notifiable, $this->simpleNotification()));
    }

    /**
     * Test the Ntfy facade fake intercepts channel deliveries.
     */
    public function test_fake_intercepts_channel_delivery(): void
    {
        config(['ntfy.enabled' => true]);

        Http::fake();

        $fake = NtfyFacade::fake();

        $channel = new NtfyChannel($this->app->make(Ntfy::class));

        $notification = new class extends Notification implements NtfyNotification
        {
            public function toNtfy(object $notifiable): Message
            {
                $message = new Message;
                $message->title('Fake title');

                return $message;
            }
        };

        $response = $channel->send($this->routedNotifiable(topic: 'alerts'), $notification);

        $this->assertInstanceOf(FakeMessageResponse::class, $response);
        $this->assertNotNull($response->id());
        $this->assertSame('alerts', $response->topic());
        $this->assertSame('Fake title', $response->title());

        $fake->assertSent(function (Message $message): bool {
            $data = $message->getData();

            return $data['topic'] === 'alerts' && $data['title'] === 'Fake title';
        });

        Http::assertNothingSent();
    }

    /**
     * Create a notifiable that routes to the given ntfy server.
     */
    protected function routedNotifiable(string $url = 'https://ntfy.sh/', ?string $topic = 'alerts'): object
    {
        return new class($url, $topic)
        {
            public function __construct(
                protected string $url,
                protected ?string $topic,
            ) {
                //
            }

            public function routeNotificationFor($channel, $notification)
            {
                return ServerInfo::createWithoutAuth(
                    url: $this->url,
                    topic: $this->topic,
                );
            }
        };
    }
}
