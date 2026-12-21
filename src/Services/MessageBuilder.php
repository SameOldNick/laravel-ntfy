<?php

namespace SameOldNick\Ntfy\Services;

use Illuminate\Support\Traits\ForwardsCalls;
use InvalidArgumentException;
use Ntfy\Action\Broadcast;
use Ntfy\Action\Http;
use Ntfy\Action\View;
use Ntfy\Message;
use SameOldNick\Ntfy\DTOs\MessageWithAttachment;

/**
 * Fluent builder for composing ntfy Message instances.
 */
class MessageBuilder
{
    use ForwardsCalls;

    protected Message $message;

    protected ?string $attachmentPath = null;

    protected ?string $attachmentDisk = null;

    protected ?string $attachmentContent = null;

    protected ?string $attachmentFilename = null;

    protected ?string $attachmentUrl = null;

    protected string $attachmentUrlName = '';

    /**
     * Create a new builder instance.
     */
    public function __construct()
    {
        $this->message = new Message;
    }

    /**
     * Static constructor for quick chaining.
     */
    public static function make(): self
    {
        return new self;
    }

    /**
     * Set the required topic for the message.
     */
    public function topic(string $topic): self
    {
        $this->message->topic($topic);

        return $this;
    }

    /**
     * Set the message title.
     */
    public function title(string $title): self
    {
        $this->message->title($title);

        return $this;
    }

    /**
     * Set the plaintext body.
     */
    public function body(string $body): self
    {
        $this->message->body($body);

        return $this;
    }

    /**
     * Set a markdown-formatted body.
     */
    public function markdown(string $markdown): self
    {
        $this->message->markdownBody($markdown);

        return $this;
    }

    /**
     * Set the message priority (1-5).
     */
    public function priority(int $priority): self
    {
        $this->message->priority($priority);

        return $this;
    }

    /**
     * Attach tags (emojis or strings).
     *
     * @param  array<int, string|int>  $tags
     */
    public function tags(array $tags): self
    {
        $this->message->tags($tags);

        return $this;
    }

    /**
     * Schedule delivery with a delay string (e.g. "10m", "1h").
     */
    public function schedule(string $delay): self
    {
        $this->message->schedule($delay);

        return $this;
    }

    /**
     * Set a click action URL.
     */
    public function click(string $url): self
    {
        $this->message->clickAction($url);

        return $this;
    }

    /**
     * Set an icon URL for the notification.
     */
    public function icon(string $url): self
    {
        $this->message->icon($url);

        return $this;
    }

    /**
     * Set an email address to forward the notification.
     */
    public function email(string $email): self
    {
        $this->message->email($email);

        return $this;
    }

    /**
     * Attach a local file to the message.
     *
     * @param  string  $path  The path to the local file.
     * @param  string|null  $disk  The disk to use for the file.
     * @param  string|null  $filename  The filename to use for the attachment.
     */
    public function attachStorage(string $path, ?string $disk = null, ?string $filename = null): self
    {
        $this->attachmentPath = $path;
        $this->attachmentDisk = $disk;
        $this->attachmentFilename = $filename;
        $this->attachmentContent = null;
        $this->attachmentUrl = null;

        return $this;
    }

    /**
     * Attach a local file to the message by reading its content.
     *
     * @throws InvalidArgumentException if the file does not exist or cannot be read.
     */
    public function attachFile(string $path, ?string $filename = null): self
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException(sprintf('Attachment file [%s] does not exist or is not readable.', $path));
        }

        $content = file_get_contents($path);

        if ($content === false) {
            throw new InvalidArgumentException(sprintf('Attachment file [%s] could not be read.', $path));
        }

        return $this->attachContent($content, $filename);
    }

    /**
     * Attach raw content to the message.
     *
     * @param  string  $content  The raw content to attach.
     * @param  string|null  $filename  The filename to use for the attachment.
     */
    public function attachContent(string $content, ?string $filename = null): self
    {
        $this->attachmentContent = $content;
        $this->attachmentFilename = $filename;
        $this->attachmentPath = null;
        $this->attachmentDisk = null;
        $this->attachmentUrl = null;

        return $this;
    }

    /**
     * Detach any previously attached file, content, or URL.
     */
    public function removeAttachment(): self
    {
        $this->attachmentPath = null;
        $this->attachmentContent = null;
        $this->attachmentDisk = null;
        $this->attachmentFilename = null;
        $this->attachmentUrl = null;
        $this->attachmentUrlName = '';

        return $this;
    }

    /**
     * Attach a file via URL with an optional filename.
     */
    public function attachURL(string $url, string $name = ''): self
    {
        $this->attachmentUrl = $url;
        $this->attachmentUrlName = $name;
        $this->attachmentPath = null;
        $this->attachmentContent = null;
        $this->attachmentDisk = null;
        $this->attachmentFilename = null;

        return $this;
    }

    /**
     * Add an action button to the message.
     */
    public function action(Broadcast|Http|View $action): self
    {
        $this->message->action($action);

        return $this;
    }

    /**
     * Disable caching for this message.
     */
    public function disableCaching(): self
    {
        $this->message->disableCaching();

        return $this;
    }

    /**
     * Disable Firebase for this message.
     */
    public function disableFirebase(): self
    {
        $this->message->disableFirebase();

        return $this;
    }

    /**
     * Finalize and return the Message instance.
     */
    public function build(): Message|MessageWithAttachment
    {
        if ($this->attachmentPath !== null || $this->attachmentContent !== null) {
            return new MessageWithAttachment(
                $this->message,
                $this->attachmentPath,
                $this->attachmentDisk,
                $this->attachmentContent,
                $this->attachmentFilename,
            );
        }

        if ($this->attachmentUrl !== null) {
            $message = clone $this->message;
            $message->attachURL($this->attachmentUrl, $this->attachmentUrlName);

            return $message;
        }

        return $this->message;
    }

    /**
     * Reset the builder to a new Message instance.
     */
    public function reset(): self
    {
        $this->message = new Message;
        $this->removeAttachment();

        return $this;
    }

    /**
     * Dynamically proxy any other method calls to the underlying Message instance.
     *
     * @param  array<int, mixed>  $parameters
     * @return mixed
     */
    public function __call(string $method, array $parameters)
    {
        return $this->forwardCallTo($this->message, $method, $parameters);
    }
}
