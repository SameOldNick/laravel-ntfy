<?php

namespace SameOldNick\Ntfy\DTOs;

use Illuminate\Support\Facades\Storage;

class FakeMessageResponse extends MessageResponse
{
    /**
     * @return array<string, mixed>|null
     */
    public function attachment(): ?array
    {
        return is_array($this->responseData['attachment'] ?? null)
            ? $this->responseData['attachment']
            : null;
    }

    /**
     * Get the attachment content, either from the provided content or from storage.
     */
    public function getAttachmentContent(): ?string
    {
        $attachment = $this->attachment();

        if (! $attachment) {
            return null;
        }

        $content = $attachment['content'] ?? null;

        if (is_string($content)) {
            return $content;
        }

        $path = $attachment['path'] ?? null;

        if (! is_string($path)) {
            return null;
        }

        $disk = $attachment['disk'] ?? null;
        $stored = Storage::disk(is_string($disk) ? $disk : null)->get($path);

        return is_string($stored) ? $stored : null;
    }
}
