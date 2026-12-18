<?php

namespace App\Support;

use Illuminate\Support\Facades\File;
use InvalidArgumentException;

/**
 * The responsive versions of the club's photos, as `php artisan images:responsive`
 * recorded them in the manifest (config/images.php), ready for a <picture>:
 * one srcset per format, the fallback WebP, and the intrinsic size of the largest
 * version (for width/height, so nothing shifts while it loads).
 */
class ResponsiveImages
{
    /**
     * @var array<string, array{width: int, height: int, widths: list<int>}>|null
     */
    private ?array $manifest = null;

    /**
     * @return array{src: string, width: int, height: int, srcset: array{avif: string, webp: string}, thumbnailOnly: bool}
     */
    public function get(string $name): array
    {
        $entry = $this->manifest()[$name] ?? throw new InvalidArgumentException(
            "No responsive versions of \"{$name}\": run php artisan images:responsive."
        );

        $url = fn (int $width, string $format): string => asset(config('images.output')."/{$name}-{$width}.{$format}");
        $srcset = fn (string $format): string => collect($entry['widths'])
            ->map(fn (int $width): string => "{$url($width, $format)} {$width}w")
            ->implode(', ');

        // The fallback <img src>: 800 px, or the largest if smaller.
        $fallbackWidth = collect($entry['widths'])->filter(fn (int $width): bool => $width <= 800)->last() ?? $entry['widths'][0];

        return [
            'src' => $url($fallbackWidth, 'webp'),
            'width' => $entry['width'],
            'height' => $entry['height'],
            'srcset' => ['avif' => $srcset('avif'), 'webp' => $srcset('webp')],
            'thumbnailOnly' => array_key_exists($name, config('images.thumbnail_only')),
        ];
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->manifest());
    }

    /**
     * @return array<string, array{width: int, height: int, widths: list<int>}>
     */
    private function manifest(): array
    {
        $path = config('images.manifest');

        return $this->manifest ??= File::exists($path) ? File::json($path) : [];
    }
}
