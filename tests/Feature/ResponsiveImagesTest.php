<?php

use App\Support\ResponsiveImages;
use Illuminate\Support\Facades\File;

/**
 * php artisan images:responsive and the <picture> data that ResponsiveImages
 * builds from its manifest (config/images.php).
 */
function makeSourcePhoto(string $path, int $width, int $height): void
{
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, imagecolorallocate($image, 255, 212, 0));
    imagewebp($image, $path);
}

beforeEach(function () {
    $this->sourceDir = storage_path('framework/testing/photos-'.uniqid());
    $this->output = 'testing-photos-'.uniqid();
    File::ensureDirectoryExists($this->sourceDir);

    config([
        'images.source' => $this->sourceDir,
        'images.output' => $this->output,
        'images.manifest' => "{$this->sourceDir}/responsive.json",
        'images.thumbnail_only' => ['tiny' => 360],
    ]);
});

afterEach(function () {
    File::deleteDirectory($this->sourceDir);
    File::deleteDirectory(public_path($this->output));
});

test('it makes a WebP and an AVIF per width, never wider than the original or the thumbnail limit', function () {
    makeSourcePhoto("{$this->sourceDir}/wide.webp", 1500, 1000);
    makeSourcePhoto("{$this->sourceDir}/tiny.webp", 721, 542);

    $this->artisan('images:responsive')->assertSuccessful();

    $files = collect(File::files(public_path($this->output)))->map->getFilename()->sort()->values()->all();

    expect($files)->toBe([
        'tiny-360.avif', 'tiny-360.webp',
        'wide-1200.avif', 'wide-1200.webp',
        'wide-1500.avif', 'wide-1500.webp',
        'wide-480.avif', 'wide-480.webp',
        'wide-800.avif', 'wide-800.webp',
    ])
        ->and(getimagesize(public_path("{$this->output}/wide-800.avif"))[0])->toBe(800)
        ->and(getimagesize(public_path("{$this->output}/tiny-360.webp"))[1])->toBe(271)
        ->and(File::json(config('images.manifest')))->toBe([
            'tiny' => ['width' => 360, 'height' => 271, 'widths' => [360]],
            'wide' => ['width' => 1500, 'height' => 1000, 'widths' => [480, 800, 1200, 1500]],
        ]);
});

test('it keeps up-to-date files and removes those whose source is gone', function () {
    makeSourcePhoto("{$this->sourceDir}/wide.webp", 900, 600);
    makeSourcePhoto("{$this->sourceDir}/gone.webp", 600, 600);
    $this->artisan('images:responsive')->assertSuccessful();

    File::delete("{$this->sourceDir}/gone.webp");

    $this->artisan('images:responsive')
        ->expectsOutputToContain('1 photos, 0 files written, 4 stale files removed.')
        ->assertSuccessful();

    expect(File::exists(public_path("{$this->output}/gone-480.webp")))->toBeFalse()
        ->and(File::exists(public_path("{$this->output}/wide-900.webp")))->toBeTrue();
});

test('it builds the picture sources, the fallback and the intrinsic size', function () {
    makeSourcePhoto("{$this->sourceDir}/wide.webp", 1500, 1000);
    $this->artisan('images:responsive')->assertSuccessful();

    $url = "http://localhost/{$this->output}/wide";

    expect(app(ResponsiveImages::class)->get('wide'))->toBe([
        'src' => "{$url}-800.webp",
        'width' => 1500,
        'height' => 1000,
        'srcset' => [
            'avif' => "{$url}-480.avif 480w, {$url}-800.avif 800w, {$url}-1200.avif 1200w, {$url}-1500.avif 1500w",
            'webp' => "{$url}-480.webp 480w, {$url}-800.webp 800w, {$url}-1200.webp 1200w, {$url}-1500.webp 1500w",
        ],
        'thumbnailOnly' => false,
    ]);
});

test('an unknown photo is an error', function () {
    app(ResponsiveImages::class)->get('missing');
})->throws(InvalidArgumentException::class);

test('every photo of the club has its responsive versions committed', function () {
    config(['images.source' => resource_path('images/fotos'), 'images.output' => 'images/fotos', 'images.manifest' => resource_path('images/responsive.json')]);
    $manifest = File::json(config('images.manifest'));

    foreach (File::glob(resource_path('images/fotos/*.webp')) as $source) {
        $name = pathinfo($source, PATHINFO_FILENAME);

        expect($manifest)->toHaveKey($name);

        foreach ($manifest[$name]['widths'] as $width) {
            expect(public_path("images/fotos/{$name}-{$width}.webp"))->toBeFile()
                ->and(public_path("images/fotos/{$name}-{$width}.avif"))->toBeFile();
        }
    }

    expect($manifest['jugador-baja-resolucion']['widths'])->toBe([360]);
});
