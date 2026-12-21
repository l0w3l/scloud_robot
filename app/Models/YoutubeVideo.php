<?php

namespace App\Models;

use App\Data\YtDlp\Youtube\YoutubeThumdnailData;
use App\Data\YtDlp\Youtube\YoutubeVideoData;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property string $youtube_id
 * @property string $title
 * @property string|null $fulltitle
 * @property string|null $thumbnail
 * @property int|null $duration
 * @property int $metadata_version
 * @property array<array-key, mixed>|null $categories
 * @property array<array-key, mixed>|null $tags
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, YoutubeVideoFormat> $formats
 * @property-read int|null $formats_count
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideo newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideo newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideo query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideo whereCategories($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideo whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideo whereDuration($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideo whereFulltitle($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideo whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideo whereTags($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideo whereThumbnail($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideo whereTitle($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideo whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideo whereYoutubeId($value)
 *
 * @mixin \Eloquent
 */
class YoutubeVideo extends Model
{
    public const METADATA_VERSION = 2;

    protected $fillable = [
        'youtube_id',
        'title',
        'fulltitle',
        'thumbnail',
        'duration',
        'metadata_version',
        'categories',
        'tags',
    ];

    protected $casts = [
        'metadata_version' => 'integer',
        'categories' => 'array',
        'tags' => 'array',
    ];

    public function formats(): HasMany
    {
        return $this->hasMany(YoutubeVideoFormat::class)
            ->orderByDesc('audio_is_original')
            ->orderBy('id');
    }

    public static function createFor(YoutubeVideoData $youtubeVideoData): self
    {
        return DB::transaction(function () use ($youtubeVideoData) {
            $thumbnail = collect($youtubeVideoData->thumbnails)->filter(
                fn (YoutubeThumdnailData $thumbnail) => $thumbnail->url !== ''
                    && ! ($thumbnail->width > 320 || $thumbnail->width === null || $thumbnail->height > 320 || $thumbnail->height === null)
            )->last();

            $payload = [
                'title' => $youtubeVideoData->title,
                'fulltitle' => $youtubeVideoData->fulltitle,
                'thumbnail' => $thumbnail->url ?? ($youtubeVideoData->thumbnail ?: null),
                'duration' => $youtubeVideoData->duration,
                'categories' => $youtubeVideoData->categories,
                'tags' => $youtubeVideoData->tags,
            ];

            $youtubeVideo = self::where('youtube_id', $youtubeVideoData->youtube_id)->first();

            if ($youtubeVideo === null) {
                $youtubeVideo = self::create([
                    'youtube_id' => $youtubeVideoData->youtube_id,
                    ...$payload,
                    'metadata_version' => self::METADATA_VERSION,
                ]);
                $youtubeVideo->formats()->createMany(self::formatPayloads($youtubeVideoData));

                return $youtubeVideo;
            }

            if ($youtubeVideo->metadata_version < self::METADATA_VERSION) {
                $youtubeVideo->update([
                    ...$payload,
                    'metadata_version' => self::METADATA_VERSION,
                ]);
                self::syncFormats($youtubeVideo, $youtubeVideoData);
            }

            return $youtubeVideo;
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function formatPayloads(YoutubeVideoData $youtubeVideoData): array
    {
        $allowed = [
            'format_id',
            'filesize',
            'width',
            'height',
            'resolution',
            'audio_language',
            'audio_label',
            'audio_is_original',
        ];

        return array_map(
            fn (array $format): array => Arr::only($format, $allowed),
            $youtubeVideoData->toArray()['formats'],
        );
    }

    private static function syncFormats(self $youtubeVideo, YoutubeVideoData $youtubeVideoData): void
    {
        $existing = YoutubeVideoFormat::where('youtube_video_id', $youtubeVideo->id)
            ->get()
            ->keyBy('format_id');
        $payloads = self::formatPayloads($youtubeVideoData);
        $keep = [];

        foreach ($payloads as $payload) {
            $formatId = (string) $payload['format_id'];
            $keep[] = $formatId;

            /** @var YoutubeVideoFormat|null $current */
            $current = $existing->get($formatId);
            if ($current !== null) {
                $current->update($payload);
            } else {
                YoutubeVideoFormat::create([
                    'youtube_video_id' => $youtubeVideo->id,
                    ...$payload,
                ]);
            }
        }

        YoutubeVideoFormat::where('youtube_video_id', $youtubeVideo->id)
            ->whereNotIn('format_id', $keep)
            ->delete();
    }

    public function url(): string
    {
        return 'https://youtu.be/'.$this->youtube_id;
    }
}
