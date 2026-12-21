<?php

namespace App\Models;

use App\Data\YtDlp\Generic\GenericFormatData;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $generic_media_id
 * @property string $kind
 * @property string $label
 * @property string $selector
 * @property string $format_key
 * @property int|null $filesize
 * @property int|null $width
 * @property int|null $height
 * @property string|null $ext
 * @property string|null $file_id
 * @property-read GenericMedia $media
 */
class GenericMediaFormat extends Model
{
    protected $table = 'generic_media_formats';

    protected $fillable = [
        'generic_media_id',
        'kind',
        'label',
        'selector',
        'format_key',
        'filesize',
        'width',
        'height',
        'ext',
        'file_id',
    ];

    protected function casts(): array
    {
        return [
            'filesize' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
        ];
    }

    public function media(): BelongsTo
    {
        return $this->belongsTo(GenericMedia::class, 'generic_media_id');
    }

    public function toFormatData(): GenericFormatData
    {
        return new GenericFormatData(
            kind: $this->kind,
            label: $this->label,
            selector: $this->selector,
            filesize: $this->filesize,
            width: $this->width,
            height: $this->height,
            ext: $this->ext,
        );
    }
}
