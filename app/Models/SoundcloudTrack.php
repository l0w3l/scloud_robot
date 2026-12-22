<?php

namespace App\Models;

use App\Data\YtDlp\Soundcloud\SoundcloudTrackInfoData;
use App\Services\Media\SoundcloudCoverService;
use App\Telegram\Keyboards\Inline\Soundcloud\Track\TrackInlineKeyboardFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Lowel\Telepath\Facades\Extrasense;
use Lowel\Telepath\Facades\SpiritBox;
use Phptg\BotApi\FailResult;
use Phptg\BotApi\Type\InputFile;
use Phptg\BotApi\Type\Message;
use Phptg\BotApi\Type\ReplyParameters;

/**
 * @property int $id
 * @property int $soundcloud_id
 * @property string $uploader
 * @property int $uploader_id
 * @property Carbon $timestamp
 * @property string $title
 * @property string $track
 * @property string $description
 * @property float $duration
 * @property string $page_url
 * @property array<array-key, mixed>|null $genres
 * @property array<array-key, mixed>|null $tags
 * @property array<array-key, mixed>|null $artists
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, SoundcloudFormat> $formats
 * @property-read int|null $formats_count
 * @property-read Collection<int, SoundcloudThumbnail> $thumbnails
 * @property-read int|null $thumbnails_count
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SoundcloudTrack newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SoundcloudTrack newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SoundcloudTrack query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SoundcloudTrack whereArtists($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SoundcloudTrack whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SoundcloudTrack whereDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SoundcloudTrack whereDuration($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SoundcloudTrack whereGenres($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SoundcloudTrack whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SoundcloudTrack wherePageUrl($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SoundcloudTrack whereSoundcloudId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SoundcloudTrack whereTags($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SoundcloudTrack whereTimestamp($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SoundcloudTrack whereTitle($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SoundcloudTrack whereTrack($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SoundcloudTrack whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SoundcloudTrack whereUploader($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SoundcloudTrack whereUploaderId($value)
 *
 * @property string|null $file_id
 * @property string|null $short_url
 * @property Carbon|null $thumbnail_synced_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SoundcloudTrack whereFileId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SoundcloudTrack whereShortUrl($value)
 *
 * @property-read Collection<int, User> $users
 * @property-read int|null $users_count
 *
 * @mixin \Eloquent
 */
class SoundcloudTrack extends Model
{
    protected $table = 'soundcloud_tracks';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'soundcloud_id',
        'file_id',
        'uploader',
        'uploader_id',
        'timestamp',
        'title',
        'track',
        'description',
        'duration',
        'page_url',
        'short_url',
        'thumbnail_synced_at',
        'genres',
        'tags',
        'artists',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'soundcloud_id' => 'integer',
            'uploader_id' => 'integer',
            'timestamp' => 'datetime',
            'duration' => 'float',
            'genres' => 'array',
            'tags' => 'array',
            'artists' => 'array',
            'thumbnail_synced_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * Get the thumbnails for the track.
     *
     * @return HasMany<SoundcloudThumbnail, $this>
     */
    public function thumbnails(): HasMany
    {
        return $this->hasMany(SoundcloudThumbnail::class, 'track_id');
    }

    /**
     * Get the formats for the track.
     */
    public function formats(): HasMany
    {
        return $this->hasMany(SoundcloudFormat::class, 'track_id');
    }

    /**
     * Get the users that have this track.
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(
            User::class,
            'user_soundcloud_tracks',
            'soundcloud_track_id',
            'user_id'
        )->withTimestamps();
    }

    public static function createFrom(string $filePath, SoundcloudTrackInfoData $metadata): self
    {
        $thumbnailPath = null;
        try {
            $thumbnails = $metadata->thumbnails?->toArray() ?? [];
            $coverService = app(SoundcloudCoverService::class);
            $artworkUrl = $coverService->bestUrl($thumbnails);
            $thumbnailPath = $coverService->prepare($artworkUrl);
            $coverUrl = $artworkUrl ?: ($metadata->page_url ?: $metadata->webpage_url);
            $thumbnailSyncedAt = $thumbnailPath !== null || $artworkUrl === null ? now() : null;

            try {
                $message = SpiritBox::sendAudio(
                    new InputFile($filePath),
                    config('services.telegram.storage_chat_id'),
                    thumbnail: $thumbnailPath !== null ? new InputFile($thumbnailPath) : null,
                    caption: '@'.Extrasense::profile()->username,
                    replyMarkup: (new TrackInlineKeyboardFactory)->make([
                        'song_url' => $metadata->page_url ?: $metadata->webpage_url,
                        'cover_url' => $coverUrl,
                    ])->build()
                );
            } finally {
                if ($thumbnailPath !== null && is_file($thumbnailPath)) {
                    File::delete($thumbnailPath);
                }
            }
            if ($message instanceof FailResult) {
                throw new \RuntimeException('Telegram rejected the track upload: '.($message->description ?? 'unknown error'));
            }
            $fileId = $message->audio?->fileId;
            if (! is_string($fileId) || $fileId === '') {
                throw new \RuntimeException('Telegram did not return an audio file_id.');
            }

            $title = $metadata->title ?: ($metadata->track ?: 'Track');
            $track = $metadata->track ?: $title;

            $soundcloudTrack = DB::transaction(function () use ($metadata, $fileId, $title, $track, $thumbnailSyncedAt): self {
                $existing = self::whereSoundcloudId($metadata->soundcloud_id)->first();
                $attributes = [
                    'file_id' => $fileId,
                    'uploader' => $metadata->uploader ?: 'Unknown',
                    'uploader_id' => $metadata->uploader_id ?? 0,
                    'timestamp' => $metadata->timestamp ? Carbon::createFromTimestamp($metadata->timestamp) : now(),
                    'title' => $title,
                    'track' => $track,
                    'description' => $metadata->description,
                    'duration' => $metadata->duration ?? 0,
                    'page_url' => $metadata->page_url ?: $metadata->webpage_url,
                    'short_url' => $metadata->short_url ?: ($existing?->short_url),
                    'thumbnail_synced_at' => $thumbnailSyncedAt,
                    'genres' => $metadata->genres,
                    'tags' => $metadata->tags,
                    'artists' => $metadata->artists,
                ];

                if ($existing !== null) {
                    $existing->update($attributes);
                    $existing->thumbnails()->delete();
                    $existing->formats()->delete();
                    $soundcloudTrack = $existing;
                } else {
                    $soundcloudTrack = self::create([
                        'soundcloud_id' => $metadata->soundcloud_id,
                        ...$attributes,
                    ]);
                }

                $thumbnails = $metadata->thumbnails?->toArray() ?? [];
                if ($thumbnails !== []) {
                    $soundcloudTrack->thumbnails()->createMany($thumbnails);
                }
                $formats = array_map(static fn (array $format): array => [
                    'format_id' => (string) ($format['format_id'] ?? ''),
                    'url' => (string) ($format['url'] ?? ''),
                    'protocol' => (string) ($format['protocol'] ?? ''),
                    'quality' => (int) ($format['quality'] ?? 0),
                    'filesize_approx' => (int) ($format['filesize_approx'] ?? 0),
                    'format' => (string) ($format['format'] ?? ''),
                ], $metadata->formats?->toArray() ?? []);
                if ($formats !== []) {
                    $soundcloudTrack->formats()->createMany($formats);
                }

                $soundcloudTrack->users()->syncWithoutDetaching([Auth::guard('telegram')->user()->id]);

                return $soundcloudTrack;
            });

            return $soundcloudTrack;
        } finally {
            File::delete($filePath);
        }
    }

    public function coverUrl(): ?string
    {
        $thumbnails = $this->relationLoaded('thumbnails') ? $this->thumbnails : $this->thumbnails()->get();

        return app(SoundcloudCoverService::class)->bestUrl($thumbnails);
    }

    public function send(bool $reply = true): Message|FailResult
    {
        $coverUrl = $this->coverUrl();
        $context = $reply ? Extrasense::message() : null;

        return SpiritBox::sendAudio(
            $this->file_id,
            caption: '@'.Extrasense::profile()->username,
            replyParameters: $context !== null ? new ReplyParameters($context->messageId, $context->chat->id) : null,
            replyMarkup: (new TrackInlineKeyboardFactory)->make([
                'song_url' => $this->page_url,
                'cover_url' => $coverUrl ?: $this->page_url,
            ])->build()
        );
    }

    /**
     * @return Collection<int, SoundcloudTrack>
     */
    public static function search(string $rawText, int $offset, int $limit): Collection
    {
        $needle = '%'.mb_strtolower($rawText).'%';

        return self::where(function ($query) use ($needle): void {
            $query->whereRaw('LOWER(title) LIKE ?', [$needle])
                ->orWhereRaw('LOWER(track) LIKE ?', [$needle])
                ->orWhereRaw('LOWER(artists) LIKE ?', [$needle])
                ->orWhereRaw('LOWER(uploader) LIKE ?', [$needle]);
        })
            ->offset($offset)
            ->limit($limit)
            ->get();
    }
}
