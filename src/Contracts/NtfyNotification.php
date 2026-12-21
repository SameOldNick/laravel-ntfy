<?php

namespace SameOldNick\Ntfy\Contracts;

use Ntfy\Message;
use SameOldNick\Ntfy\DTOs\MessageWithAttachment;
use SameOldNick\Ntfy\Messages\NtfyMessage;

interface NtfyNotification
{
    /**
     * Convert the notification to an ntfy Message.
     */
    public function toNtfy(object $notifiable): Message|MessageWithAttachment|NtfyMessage;
}
