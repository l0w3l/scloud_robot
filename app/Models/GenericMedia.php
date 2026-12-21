<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $url_hash
 * @property string $source_url
 * @property string|null $webpage_url
 * @property string|null $extractor
 * @property string|null $media_id
 * @property string|null $title
 * @property string|null $uploader
 * @property int|null $duration
 * @property string|null $thumbnail
 * @property bool $is_live
 * @property-read Collection<int, GenericMediaFormat> $formats
 */
class GenericMedia extends Model
{
    protected $table = 'generic_media';

    protected $fillable = [
        'url_hash',
        'source_url',
        'webpage_url',
        'extractor',
        'media_id',
        'title',
        'uploader',
        'duration',
        'thumbnail',
        'is_live',
    ];

    protected function casts(): array
    {
        return [
            'duration' => 'integer',
            'is_live' => 'boolean',
        ];
    }

    public function formats(): HasMany
    {
        return $this->hasMany(GenericMediaFormat::class);
    }

    public function displayUrl(): string
    {
        $url = $this->webpage_url ?: $this->source_url;

        return str_starts_with($url, 'http://') || str_starts_with($url, 'https://') ? $url : $this->source_url;
    }
}
