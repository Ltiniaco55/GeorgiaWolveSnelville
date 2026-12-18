<?php

namespace App\Console\Commands;

use GdImage;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Makes the responsive versions of the club's photos (config/images.php): for
 * every WebP in the source folder, one WebP and one AVIF per width, never wider
 * than the original (nor than its `thumbnail_only` limit), and the manifest that
 * ResponsiveImages reads. Files that are already newer than their source are
 * kept (unless --force); generated files whose source is gone are deleted.
 */
#[Signature('images:responsive {--force : Regenerate every file, even if it is up to date}')]
#[Description('Generate the responsive WebP and AVIF versions of the club photos')]
class BuildResponsiveImages extends Command
{
    public function handle(): int
    {
        $source = config('images.source');
        $outputPath = public_path(config('images.output'));
        $sources = File::glob("{$source}/*.webp");

        if ($sources === []) {
            $this->error("No WebP photos in {$source}.");

            return self::FAILURE;
        }

        File::ensureDirectoryExists($outputPath);

        $manifest = [];
        $expectedFiles = [];
        $written = 0;

        foreach ($sources as $sourceFile) {
            $name = pathinfo($sourceFile, PATHINFO_FILENAME);
            [$width, $height] = getimagesize($sourceFile) ?: throw new RuntimeException("Cannot read {$sourceFile}.");
            $widths = $this->widthsFor($name, $width);
            $image = null;

            foreach ($widths as $targetWidth) {
                foreach (['webp', 'avif'] as $format) {
                    $target = "{$outputPath}/{$name}-{$targetWidth}.{$format}";
                    $expectedFiles[] = $target;

                    if (! $this->option('force') && File::exists($target) && File::lastModified($target) >= File::lastModified($sourceFile)) {
                        continue;
                    }

                    $image ??= imagecreatefromwebp($sourceFile) ?: throw new RuntimeException("Cannot decode {$sourceFile}.");
                    $this->write($image, $targetWidth, $this->heightFor($targetWidth, $width, $height), $target, $format);
                    $written++;
                }
            }

            $largest = max($widths);
            $manifest[$name] = [
                'width' => $largest,
                'height' => $this->heightFor($largest, $width, $height),
                'widths' => $widths,
            ];

            $this->line(sprintf('  %s: %s', $name, implode(', ', $widths)));
        }

        $stale = array_diff(File::glob("{$outputPath}/*.{webp,avif}", GLOB_BRACE), $expectedFiles);
        File::delete($stale);

        ksort($manifest);
        File::put(config('images.manifest'), json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $this->info(sprintf('%d photos, %d files written, %d stale files removed.', count($manifest), $written, count($stale)));

        return self::SUCCESS;
    }

    /**
     * The widths to make: the configured ones, each capped at the original width
     * and at the photo's thumbnail limit.
     *
     * @return list<int>
     */
    private function widthsFor(string $name, int $originalWidth): array
    {
        $limit = min($originalWidth, config("images.thumbnail_only.{$name}") ?? PHP_INT_MAX);
        $widths = array_map(fn (int $width): int => min($width, $limit), config('images.widths'));
        $widths = array_values(array_unique($widths));
        sort($widths);

        return $widths;
    }

    /**
     * The height at a width, keeping the original's proportions (the same value
     * in the files and in the manifest).
     */
    private function heightFor(int $width, int $originalWidth, int $originalHeight): int
    {
        return max(1, (int) round($originalHeight * $width / $originalWidth));
    }

    private function write(GdImage $image, int $width, int $height, string $target, string $format): void
    {
        $resized = imagescale($image, $width, $height, IMG_BICUBIC) ?: throw new RuntimeException("Cannot resize to {$width} px.");
        $quality = config("images.quality.{$format}");

        $saved = $format === 'avif'
            ? imageavif($resized, $target, $quality, 6)
            : imagewebp($resized, $target, $quality);

        if (! $saved) {
            throw new RuntimeException("Cannot write {$target}.");
        }
    }
}
