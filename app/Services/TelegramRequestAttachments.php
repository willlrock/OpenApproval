<?php

namespace App\Services;

use App\Models\RequestAttachment;
use Illuminate\Support\Facades\Cache;

class TelegramRequestAttachments
{
    /**
     * File descriptor for a document or photo sent to a creation dialog, or null
     * when the message carries neither. Shared by the expense and supply dialogs.
     *
     * @return array{file_id: string, file_type: string, original_name: ?string, file_size: ?int}|null
     */
    public function fromMessage(?\SergiX44\Nutgram\Telegram\Types\Message\Message $message): ?array
    {
        if ($message?->document) {
            $mime = $message->document->mime_type ?? '';

            return [
                'file_id' => $message->document->file_id,
                'file_type' => str_contains($mime, 'pdf') ? 'pdf' : 'document',
                'original_name' => mb_substr($message->document->file_name ?? '', 0, 255) ?: null,
                'file_size' => $message->document->file_size ?? null,
            ];
        }
        if ($message?->photo) {
            $photos = $message->photo;
            $photo = end($photos);

            return ['file_id' => $photo->file_id, 'file_type' => 'jpg', 'original_name' => null, 'file_size' => $photo->file_size ?? null];
        }

        return null;
    }

    /** Returns the accepted files, or null when the new file exceeds a limit. */
    public function append(string $key, array $initial, array $file): ?array
    {
        if (($file['file_size'] ?? 0) > RequestAttachment::MAX_KILOBYTES * 1024) {
            return null;
        }

        return Cache::lock($key.':lock', 5)->block(3, function () use ($key, $initial, $file) {
            $files = Cache::get($key, $initial);
            if (in_array($file['file_id'], array_column($files, 'file_id'), true)) {
                return $files;
            }
            if (count($files) >= RequestAttachment::MAX_FILES) {
                return null;
            }
            $files[] = $file;
            Cache::put($key, $files, 3600);

            return $files;
        });
    }
}
