<?php

namespace SameOldNick\Ntfy\Tests\Unit;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Mockery\MockInterface;
use Ntfy\Exception\EndpointException;
use Ntfy\Exception\NtfyException;
use Ntfy\Message;
use SameOldNick\Ntfy\DTOs\FakeMessageResponse;
use SameOldNick\Ntfy\DTOs\MessageResponse;
use SameOldNick\Ntfy\DTOs\MessageWithAttachment;
use SameOldNick\Ntfy\DTOs\ServerInfo;
use SameOldNick\Ntfy\Exceptions\InvalidServerUrlException;
use SameOldNick\Ntfy\Facades\Ntfy as NtfyFacade;
use SameOldNick\Ntfy\Services\Client;
use SameOldNick\Ntfy\Services\MessageBuilder;
use SameOldNick\Ntfy\Services\Ntfy;
use SameOldNick\Ntfy\Tests\TestCase;

class NtfyServiceTest extends TestCase
{
    protected Ntfy $ntfy;

    protected MockInterface|Ntfy $ntfyMock;

    protected MockInterface|Client $clientMock;

    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->ntfy = new Ntfy;
    }

    /**
     * Test that the ntfy config is injected when resolved from the container.
     */
    public function test_config_is_injected_from_config_repository(): void
    {
        config()->set('ntfy.enabled', true);
        config()->set('ntfy.http', ['timeout' => 42]);

        $ntfy = $this->app->make(Ntfy::class);

        $this->assertTrue($ntfy->isChannelEnabled());

        $client = $ntfy->createClient(ServerInfo::createWithoutAuth('https://ntfy.sh/'));

        $this->assertSame(['timeout' => 42], $client->options);
    }

    /**
     * Test that Ntfy service initializes properly with basic config.
     */
    public function test_ntfy_service_initializes_with_token_config(): void
    {
        $config = [
            'global' => [
                'server_url' => 'https://ntfy.example.com/',
                'auth_token' => 'test-token-123',
            ],
        ];

        config()->set('ntfy', $config);

        $serverInfo = ServerInfo::fromConfig();

        $ntfy = new Ntfy;
        $client = $ntfy->createClient($serverInfo);

        $this->assertEquals('https://ntfy.example.com/', $client->server->get());
        $this->assertEquals('test-token-123', $client->auth->getToken());
    }

    /**
     * Test that Ntfy service initializes properly with basic config.
     */
    public function test_ntfy_service_initializes_with_auth_config(): void
    {
        $config = [
            'global' => [
                'server_url' => 'https://ntfy.example.com/',
                'auth_username' => 'testuser',
                'auth_password' => 'testpass',
            ],
        ];

        config()->set('ntfy', $config);

        $serverInfo = ServerInfo::fromConfig();

        $ntfy = new Ntfy;
        $client = $ntfy->createClient($serverInfo);

        $this->assertEquals('https://ntfy.example.com/', $client->server->get());
        $this->assertEquals('testuser', $client->auth->getUsername());
        $this->assertEquals('testpass', $client->auth->getPassword());
    }

    /**
     * Test that Ntfy creates a client without authentication.
     */
    public function test_creates_client_without_auth(): void
    {
        $config = [
            'global' => [
                'server_url' => 'https://ntfy.example.com/',
            ],
        ];

        config()->set('ntfy', $config);

        $serverInfo = ServerInfo::fromConfig();

        $ntfy = new Ntfy;
        $client = $ntfy->createClient($serverInfo);

        $this->assertEquals('https://ntfy.example.com/', $client->server->get());
        $this->assertNull($client->auth);
    }

    /**
     * Test that createClient throws for an invalid server URL.
     */
    public function test_create_client_throws_for_invalid_server_url(): void
    {
        $serverInfo = ServerInfo::createWithoutAuth('ntfy.example.com');

        $this->expectException(InvalidServerUrlException::class);

        $this->ntfy->createClient($serverInfo);
    }

    /**
     * Test that createClient throws for a URL without a host.
     *
     * This is stricter than the ntfy library, which only checks the scheme.
     */
    public function test_create_client_throws_for_url_without_host(): void
    {
        $serverInfo = ServerInfo::createWithoutAuth('https://');

        $this->expectException(InvalidServerUrlException::class);

        $this->ntfy->createClient($serverInfo);
    }

    /**
     * Test the invalid server URL exception extends the library exception.
     *
     * Existing catch blocks for Ntfy\Exception\NtfyException must keep working.
     */
    public function test_invalid_server_url_exception_extends_library_exception(): void
    {
        $serverInfo = ServerInfo::createWithoutAuth('ftp://ntfy.example.com/');

        try {
            $this->ntfy->createClient($serverInfo);

            $this->fail('Expected an InvalidServerUrlException to be thrown.');
        } catch (InvalidServerUrlException $e) {
            $this->assertInstanceOf(NtfyException::class, $e);
            $this->assertStringContainsString('ftp://ntfy.example.com/', $e->getMessage());
        }
    }

    /**
     * Test that send throws for an invalid server URL.
     */
    public function test_send_throws_for_invalid_server_url(): void
    {
        Http::fake();

        $message = new Message;
        $message->topic('test-topic');
        $message->body('Test Body');

        $this->expectException(InvalidServerUrlException::class);

        $this->ntfy->send($message, ServerInfo::createWithoutAuth('not-a-url'));
    }

    /**
     * Test HTTP options are merged recursively with per-server options.
     */
    public function test_http_options_are_merged_recursively(): void
    {
        config()->set('ntfy.http', [
            'timeout' => 30,
            'retry' => [
                'enabled' => true,
                'max_attempts' => 5,
                'delay' => 250,
            ],
        ]);

        $ntfy = new Ntfy(httpOptions: config('ntfy.http'));

        $serverInfo = ServerInfo::createWithoutAuth(
            url: 'https://ntfy.sh/',
            http: [
                'timeout' => 15,
                'retry' => [
                    'max_attempts' => 2,
                ],
            ],
        );

        $client = $ntfy->createClient($serverInfo);

        $this->assertSame(15, $client->options['timeout'] ?? null);
        $this->assertSame(true, $client->options['retry']['enabled'] ?? null);
        $this->assertSame(2, $client->options['retry']['max_attempts'] ?? null);
        $this->assertSame(250, $client->options['retry']['delay'] ?? null);
    }

    /**
     * Test top-level HTTP options apply when using ServerInfo::fromConfig().
     */
    public function test_top_level_http_options_apply_to_server_info_from_config(): void
    {
        config()->set('ntfy.http', ['timeout' => 42]);
        config()->set('ntfy.global', [
            'server_url' => 'https://ntfy.example.com/',
        ]);

        $ntfy = new Ntfy(httpOptions: config('ntfy.http'));
        $client = $ntfy->createClient(ServerInfo::fromConfig());

        $this->assertSame(42, $client->options['timeout'] ?? null);
    }

    /**
     * Test a successful non-JSON response returns an empty MessageResponse.
     */
    public function test_non_json_success_response_returns_empty_message_response(): void
    {
        Http::fake([
            'https://ntfy.sh/*' => Http::response('', 200, ['Content-Type' => 'text/plain']),
        ]);

        $message = new Message;
        $message->topic('test-topic');

        $response = $this->ntfy->send($message, ServerInfo::createWithoutAuth('https://ntfy.sh/'));

        $this->assertInstanceOf(MessageResponse::class, $response);
        $this->assertNull($response->id());
    }

    /**
     * Test that Ntfy sends a message via the client.
     */
    public function test_ntfy_sends_message_mocked(): void
    {
        $this->createMocks();

        $message = new Message;
        $message->topic('test-topic');
        $message->title('Test Title');
        $message->body('Test Body');

        $result = $this->ntfyMock->send($message, ServerInfo::fromConfig());

        $this->assertEquals('message-123', $result->id());
        $this->assertEquals('test-topic', $result->topic());
    }

    /**
     * Test that Ntfy sends a message via the client with real send method.
     */
    public function test_ntfy_sends_message(): void
    {
        $this->createMocks(false);

        $message = new Message;
        $message->topic('test-topic');
        $message->title('Test Title');
        $message->body('Test Body');

        $response = new Response(Http::response([
            'id' => 'message-123',
            'topic' => 'test-topic',
            'title' => 'Test Title',
            'message' => 'Test Body',
            'time' => time(),
        ])->wait());

        $this->clientMock
            ->shouldReceive('send')
            ->once()
            ->andReturn($response);

        $result = $this->ntfyMock->send($message, ServerInfo::fromConfig());

        $this->assertInstanceOf(MessageResponse::class, $result);
        $this->assertEquals('message-123', $result->id());
        $this->assertEquals('test-topic', $result->topic());
    }

    /**
     * Test that Ntfy sends a message with an attachment via the client.
     */
    public function test_ntfy_sends_message_with_storage_attachment(): void
    {
        Storage::fake('local');

        Storage::disk('local')->put('test-attachment.txt', 'Sample attachment content');

        $this->createMocks();

        $message = MessageBuilder::make()
            ->topic('test-topic')
            ->title('Test Title')
            ->body('Test Body')
            ->attachStorage('test-attachment.txt', 'local')
            ->build();

        $result = $this->ntfyMock->send($message, ServerInfo::fromConfig());

        $this->assertInstanceOf(FakeMessageResponse::class, $result);
        $this->assertEquals('message-123', $result->id());
        $this->assertEquals('test-topic', $result->topic());
        $this->assertEquals('test-attachment.txt', $result->attachment()['path']);
        $this->assertEquals('local', $result->attachment()['disk']);
        $this->assertEquals('Sample attachment content', $result->getAttachmentContent());
    }

    /**
     * Test that Ntfy sends a message with an attachment via the client.
     */
    public function test_ntfy_sends_message_with_content_attachment(): void
    {
        $this->createMocks();

        $message = MessageBuilder::make()
            ->topic('test-topic')
            ->title('Test Title')
            ->body('Test Body')
            ->attachContent('Sample attachment content')
            ->build();

        $result = $this->ntfyMock->send($message, ServerInfo::fromConfig());

        $this->assertInstanceOf(FakeMessageResponse::class, $result);
        $this->assertEquals('message-123', $result->id());
        $this->assertEquals('test-topic', $result->topic());
        $this->assertEquals('Sample attachment content', $result->attachment()['content']);
        $this->assertEquals('Sample attachment content', $result->getAttachmentContent());
    }

    /**
     * Test that default topic is assigned to a message with an attachment.
     */
    public function test_server_info_topic_is_assigned_to_message_with_attachment(): void
    {
        NtfyFacade::fake();

        $message = MessageBuilder::make()
            ->title('Test')
            ->attachContent('Sample attachment content')
            ->build();

        $result = NtfyFacade::send($message, ServerInfo::fromArray([
            'server_url' => 'https://ntfy.example.com/',
            'topic' => 'topic-from-server-info',
        ]));

        $this->assertInstanceOf(FakeMessageResponse::class, $result);
        $this->assertEquals('Test', $result->title());
        $this->assertEquals('topic-from-server-info', $result->topic());
    }

    /**
     * Test that default topic is assigned when not set.
     */
    public function test_server_info_topic_is_assigned(): void
    {
        NtfyFacade::fake();

        $message = new Message;
        $message->title('Test');
        $message->topic('topic-from-message'); // No topic set

        $result = NtfyFacade::send($message, ServerInfo::fromArray([
            'server_url' => 'https://ntfy.example.com/',
            'topic' => 'topic-from-server-info', // This should override the message topic
        ]));

        $this->assertInstanceOf(MessageResponse::class, $result);
        $this->assertEquals('Test', $result->title());
        $this->assertEquals('topic-from-server-info', $result->topic());
    }

    /**
     * Test that exception is thrown when client send fails.
     */
    public function test_exception_thrown_when_send_fails(): void
    {
        $this->createMocks(false);

        $message = new Message;
        $message->topic('test-topic');

        $this->clientMock
            ->shouldReceive('send')
            ->once()
            ->andThrow(new ConnectionException('Connection failed'));

        $this->expectException(NtfyException::class);

        $this->ntfyMock->send($message, ServerInfo::fromConfig());
    }

    /**
     * Test that endpoint exception is handled.
     */
    public function test_endpoint_exception_is_thrown(): void
    {
        $this->createMocks(false);

        $message = new Message;
        $message->topic('test-topic');

        $this->clientMock
            ->shouldReceive('send')
            ->once()
            ->andReturn(new Response(Http::response([], 500)->wait()));

        $this->expectException(EndpointException::class);

        $this->ntfyMock->send($message, ServerInfo::fromConfig());
    }

    /**
     * Test that multiple messages can be sent sequentially.
     */
    public function test_multiple_messages_can_be_sent(): void
    {
        $this->createMocks();

        $message1 = new Message;
        $message1->topic('topic1');
        $message1->title('First Message');

        $message2 = new Message;
        $message2->topic('topic2');
        $message2->title('Second Message');

        $result1 = $this->ntfyMock->send($message1, ServerInfo::fromConfig());
        $result2 = $this->ntfyMock->send($message2, ServerInfo::fromConfig());

        $this->assertEquals('topic1', $result1->topic());
        $this->assertEquals('First Message', $result1->title());
        $this->assertEquals('topic2', $result2->topic());
        $this->assertEquals('Second Message', $result2->title());
    }

    /**
     * Create mocks for Ntfy and Client.
     *
     * @param  bool  $mockSend  Whether to mock the send method or not
     */
    protected function createMocks(bool $mockSend = true): void
    {
        $this->clientMock = Mockery::mock(Client::class);
        $this->ntfyMock = Mockery::mock(Ntfy::class, function (MockInterface $mock) {
            $mock->makePartial()->shouldAllowMockingProtectedMethods();
        });

        if ($mockSend) {
            $this->ntfyMock
                ->shouldReceive('send')
                ->andReturnUsing(function (Message|MessageWithAttachment $message, ServerInfo $serverInfo) {
                    $data = $message instanceof MessageWithAttachment
                        ? $message->message->getData()
                        : $message->getData();

                    return new FakeMessageResponse([
                        'id' => $data['id'] ?? 'message-123',
                        'topic' => $data['topic'] ?? null,
                        'title' => $data['title'] ?? null,
                        'message' => $data['message'] ?? null,
                        'priority' => $data['priority'] ?? null,
                        'time' => time(),
                        'attachment' => $message instanceof MessageWithAttachment ? [
                            'path' => $message->path,
                            'disk' => $message->disk,
                            'content' => $message->content,
                        ] : null,
                    ]);
                });
        }

        $this->ntfyMock
            ->shouldReceive('createClient')
            ->andReturn($this->clientMock);
    }
}
