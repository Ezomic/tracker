<?php

declare(strict_types=1);

namespace App\Support;

use Anthropic\Messages\Base64ImageSource;
use Anthropic\Messages\Base64ImageSource\MediaType;
use Anthropic\Messages\ImageBlockParam;
use Anthropic\Messages\TextBlockParam;
use App\Models\Attachment;
use App\Models\AzureSync;
use App\Models\Issue;
use App\Services\AzureDevOps\AzureBoardsClient;
use finfo;
use Illuminate\Support\Facades\Storage;

/**
 * The images of a ticket, ready to show to Claude: the issue's own image
 * attachments, then images in the description that are attachments in the
 * project's own Azure organization. Nothing else is ever fetched, so a link in
 * a description cannot make the server call an address of its choosing.
 */
final class TicketImages
{
    public const int MAX_IMAGES = 5;

    public const int MAX_BYTES = 5_000_000;

    /**
     * @return list<array{media_type: MediaType, data: string}>
     */
    public static function for(Issue $issue): array
    {
        $images = [];

        foreach (self::files($issue) as $bytes) {
            $type = self::type($bytes);

            if ($type !== null) {
                $images[] = ['media_type' => $type, 'data' => base64_encode($bytes)];
            }

            if (count($images) === self::MAX_IMAGES) {
                break;
            }
        }

        return $images;
    }

    /**
     * A user message: plain text, or the images followed by the text.
     *
     * @param  list<array{media_type: MediaType, data: string}>  $images
     * @return string|list<ImageBlockParam|TextBlockParam>
     */
    public static function content(string $text, array $images): string|array
    {
        if ($images === []) {
            return $text;
        }

        $blocks = array_map(
            fn (array $image): ImageBlockParam => ImageBlockParam::with(source: Base64ImageSource::with(data: $image['data'], mediaType: $image['media_type'])),
            $images,
        );
        $blocks[] = TextBlockParam::with(text: $text);

        return $blocks;
    }

    /**
     * The Azure attachment id an image address points at, when it is an
     * attachment in this organization.
     */
    public static function azureAttachmentId(string $url, string $organization): ?string
    {
        if (preg_match('#\Ahttps://dev\.azure\.com/([^/?\#]+)/(?:[^/?\#]+/)?_apis/wit/attachments/([^/?\#]+)(?:\?[^\#]*)?\z#i', $url, $match) !== 1) {
            return null;
        }

        if (strcasecmp(rawurldecode($match[1]), $organization) !== 0 || preg_match(AzureBoardsClient::ATTACHMENT_ID, $match[2]) !== 1) {
            return null;
        }

        return strtolower($match[2]);
    }

    /**
     * The media type of an image Claude can read, judged from the bytes, or null.
     */
    public static function type(string $bytes): ?MediaType
    {
        $type = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        return is_string($type) ? MediaType::tryFrom($type) : null;
    }

    /**
     * Image addresses in Markdown, in the order they appear.
     *
     * @return list<string>
     */
    public static function urls(string $markdown): array
    {
        preg_match_all('/!\[[^\]]*\]\(\s*<?([^)\s>]+)/', $markdown, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * @return \Generator<int, string>
     */
    private static function files(Issue $issue): \Generator
    {
        $attachments = $issue->attachments()->whereIn('mime_type', array_column(MediaType::cases(), 'value'))->where('size', '<=', self::MAX_BYTES)->orderBy('id')->get();

        foreach ($attachments as $attachment) {
            $bytes = Storage::disk(Attachment::DISK)->get($attachment->path);

            if (is_string($bytes)) {
                yield $bytes;
            }
        }

        $sync = AzureSync::query()->where('project_id', $issue->project_id)->first();

        if ($sync === null) {
            return;
        }

        $client = AzureBoardsClient::for($sync);

        foreach (self::urls($issue->description ?? '') as $url) {
            $id = self::azureAttachmentId($url, $sync->organization);
            $bytes = $id === null ? null : $client->attachment($id, self::MAX_BYTES);

            if ($bytes !== null) {
                yield $bytes;
            }
        }
    }
}
