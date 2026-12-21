<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Lowel\Telepath\Facades\Extrasense;
use Lowel\Telepath\Facades\SpiritBox;
use Phptg\BotApi\FailResult;
use Phptg\BotApi\Type\Message;
use RuntimeException;

/**
 * @property int $id
 * @property int $youtube_video_id
 * @property string $format_id
 * @property string|null $file_id
 * @property int|null $filesize
 * @property string|null $resolution
 * @property string|null $audio_language
 * @property string|null $audio_label
 * @property bool $audio_is_original
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read YoutubeVideo $video
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideoFormat newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideoFormat newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideoFormat query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideoFormat whereAudioChannels($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideoFormat whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideoFormat whereFileId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideoFormat whereFilesize($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideoFormat whereFormatId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideoFormat whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideoFormat whereResolution($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideoFormat whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideoFormat whereYoutubeVideoId($value)
 *
 * @property int|null $width
 * @property int|null $height
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideoFormat whereHeight($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|YoutubeVideoFormat whereWidth($value)
 *
 * @mixin \Eloquent
 */
class YoutubeVideoFormat extends Model
{
    protected $fillable = [
        'youtube_video_id',
        'format_id',
        'file_id',
        'filesize',
        'width',
        'height',
        'resolution',
        'audio_language',
        'audio_label',
        'audio_is_original',
    ];

    protected $casts = [
        'filesize' => 'integer',
        'width' => 'integer',
        'height' => 'integer',
        'audio_is_original' => 'boolean',
    ];

    /**
     * @return BelongsTo<YoutubeVideo, $this>
     */
    public function video(): BelongsTo
    {
        return $this->belongsTo(YoutubeVideo::class, 'youtube_video_id');
    }

    public function audioDisplayLabel(): ?string
    {
        if ($this->audio_language === null && $this->audio_label === null) {
            return null;
        }

        $label = $this->audio_label ?: strtoupper((string) $this->audio_language);
        if ($this->audio_is_original) {
            $label .= ' · '.__('telegram.youtube.audio.original');
        }

        return $label !== '' ? $label : null;
    }

    public function send(): Message|FailResult
    {
        if ($this->file_id !== null) {
            if ($this->resolution === 'audio only') {
                return SpiritBox::sendAudio($this->file_id, caption: '@'.Extrasense::profile()->username);
            } else {
                return SpiritBox::sendVideo($this->file_id, caption: '@'.Extrasense::profile()->username);
            }
        }

        throw new RuntimeException("No file id specified for current format ({$this->id})");
    }

    public static function directoryName(string $formatId): string
    {
        $safe = preg_replace('/[^A-Za-z0-9._+-]/', '_', $formatId);

        return is_string($safe) && $safe !== '' ? $safe : 'format';
    }

    public function path(): string
    {
        $directory = self::directoryName($this->format_id);
        if ($this->resolution === 'audio only') {
            $path = Storage::disk('public')->path("youtube/{$this->video->youtube_id}/{$directory}/file.mp3");
        } else {
            $path = Storage::disk('public')->path("youtube/{$this->video->youtube_id}/{$directory}/file.mp4");
        }

        if (! file_exists($path)) {
            throw new RuntimeException("File for format {$this->id} was not founded ({$path})");
        }

        return $path;
    }
}
