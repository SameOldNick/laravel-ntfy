<?php

namespace SameOldNick\Ntfy\Messages;

use Ntfy\Message;
use SameOldNick\Ntfy\DTOs\MessageWithAttachment;

/**
 * Base class for class-based ntfy messages, analogous to Laravel's Mailable.
 */
abstract class NtfyMessage
{
    /**
     * Build the message to send via ntfy.
     */
    abstract public function build(): Message|MessageWithAttachment;
}
