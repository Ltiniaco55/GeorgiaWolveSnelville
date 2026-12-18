<?php

namespace App\Models;

use App\Enums\PhotoCategory;
use App\Support\ResponsiveImages;
use Database\Factories\PhotoFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A gallery photo (home "Life in the pack" and /gallery). Only photos with the
 * parents' media release (`has_media_release`) may be shown: use the `visible`
 * scope (`published` plus the local preview, config/images.php). Texts are stored
 * per locale; `text()` picks the current one.
 *
 * @property PhotoCategory $category
 * @property array<string, string> $title
 * @property array<string, string>|null $subtitle
 * @property array<string, string> $alt
 * @property string $image Photo name in resources/images/fotos, without extension (see ResponsiveImages).
 * @property int $width
 * @property int $height
 * @property bool $has_media_release
 * @property int $sort_order
 */
class Photo extends Model
{
    /** @use HasFactory<PhotoFactory> */
    use HasFactory;

    protected $fillable = [
        'category',
        'title',
        'subtitle',
        'alt',
        'image',
        'width',
        'height',
        'has_media_release',
        'sort_order',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category' => PhotoCategory::class,
            'title' => 'array',
            'subtitle' => 'array',
            'alt' => 'array',
            'has_media_release' => 'boolean',
        ];
    }

    /**
     * Photos that can be published, in their display order.
     *
     * @param  Builder<Photo>  $query
     */
    public function scopePublished(Builder $query): void
    {
        $query->where('has_media_release', true)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * The photos the site shows: the published ones; in the local environment,
     * with the preview on (PHOTOS_PREVIEW_UNRELEASED), also those without the
     * media release, to review the design.
     *
     * @param  Builder<Photo>  $query
     */
    public function scopeVisible(Builder $query): void
    {
        if (static::previewsUnreleased()) {
            $query->orderBy('sort_order')->orderBy('id');

            return;
        }

        $query->published();
    }

    public static function previewsUnreleased(): bool
    {
        return app()->isLocal() && config('images.preview_unreleased');
    }

    /**
     * One of the per-locale texts in the current locale, or in English.
     */
    public function text(string $attribute): string
    {
        $texts = $this->{$attribute} ?? [];

        return $texts[app()->getLocale()] ?? $texts['en'] ?? '';
    }

    /**
     * What the frontend needs to show the photo.
     *
     * @return array{id: int, category: string, title: string, subtitle: string, alt: string, image: array{src: string, width: int, height: int, srcset: array{avif: string, webp: string}, thumbnailOnly: bool}, width: int, height: int}
     */
    public function toCard(): array
    {
        $image = app(ResponsiveImages::class)->get($this->image);

        return [
            'id' => $this->id,
            'category' => $this->category->value,
            'title' => $this->text('title'),
            'subtitle' => $this->text('subtitle'),
            'alt' => $this->text('alt'),
            'image' => $image,
            'width' => $image['width'],
            'height' => $image['height'],
        ];
    }
}
