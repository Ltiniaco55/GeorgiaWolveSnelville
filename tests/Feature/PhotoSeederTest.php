<?php

use App\Enums\PhotoCategory;
use App\Models\Photo;
use Database\Seeders\PhotoSeeder;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * PhotoSeeder (from docs/design/fotos.md) and the local preview of photos
 * without the parents' media release (config/images.php).
 */
test('it seeds the gallery photos of the catalog, without the media release', function () {
    Photo::factory()->create(['image' => 'images/gallery/team-talk']);

    $this->seed(PhotoSeeder::class);

    $photo = Photo::query()->where('image', 'celebracion-gol')->sole();

    expect(Photo::query()->where('image', 'like', 'images/gallery/%')->exists())->toBeFalse()
        ->and(Photo::query()->where('has_media_release', true)->exists())->toBeFalse()
        ->and(Photo::query()->whereIn('image', PhotoSeeder::SITE_PHOTOS)->exists())->toBeFalse()
        // In the catalog, but its file is missing.
        ->and(Photo::query()->where('image', 'entreno-cesped')->exists())->toBeFalse()
        ->and(Photo::query()->count())->toBe(25)
        ->and($photo->category)->toBe(PhotoCategory::Matchday)
        ->and($photo->alt)->toBe(['en' => 'Player celebrating a goal pointing to the sky', 'es' => 'Jugador celebrando un gol señalando al cielo'])
        ->and($photo->title)->toBe(['en' => 'Pointing up', 'es' => 'Al cielo'])
        ->and([$photo->width, $photo->height])->toBe([1600, 2400])
        ->and(Photo::query()->where('image', 'portero-retrato')->value('category'))->toBe(PhotoCategory::Portrait);
});

test('running it again keeps a media release that was granted', function () {
    $this->seed(PhotoSeeder::class);
    Photo::query()->where('image', 'celebracion-gol')->update(['has_media_release' => true]);

    $this->seed(PhotoSeeder::class);

    expect(Photo::query()->where('has_media_release', true)->pluck('image')->all())->toBe(['celebracion-gol'])
        ->and(Photo::query()->count())->toBe(25);
});

test('the local preview shows the photos without the media release', function () {
    app()->detectEnvironment(fn (): string => 'local');
    config(['images.preview_unreleased' => true]);
    $this->seed(PhotoSeeder::class);

    $this->get('/gallery')
        ->assertInertia(fn (Assert $page) => $page
            // Every gallery photo but the thumbnail-only one.
            ->has('photos', 24)
            ->where('categories', ['training', 'matchday', 'champions', 'events', 'team', 'portrait', 'coach'])
        );

    $this->get('/')
        ->assertInertia(fn (Assert $page) => $page->has('galleryPhotos', 25));
});

test('the preview is ignored outside the local environment', function (string $environment) {
    app()->detectEnvironment(fn (): string => $environment);
    config(['images.preview_unreleased' => true]);
    $this->seed(PhotoSeeder::class);

    $this->get('/gallery')
        ->assertInertia(fn (Assert $page) => $page->where('photos', [])->where('categories', []));

    $this->get('/')
        ->assertInertia(fn (Assert $page) => $page->where('galleryPhotos', []));
})->with(['production', 'staging']);

test('without the preview, local shows only released photos too', function () {
    app()->detectEnvironment(fn (): string => 'local');
    config(['images.preview_unreleased' => false]);
    $this->seed(PhotoSeeder::class);

    $this->get('/gallery')
        ->assertInertia(fn (Assert $page) => $page->where('photos', []));
});

test('thumbnail-only photos stay out of /gallery but may be in the home trail', function () {
    Photo::factory()->create(['image' => 'jugador-baja-resolucion']);
    Photo::factory()->create(['image' => 'celebracion-gol']);

    $this->get('/gallery')
        ->assertInertia(fn (Assert $page) => $page->has('photos', 1)->where('photos.0.image.thumbnailOnly', false));

    $this->get('/')
        ->assertInertia(fn (Assert $page) => $page
            ->has('galleryPhotos', 2)
            ->where('galleryPhotos.0.image.thumbnailOnly', true)
            ->where('galleryPhotos.0.image.srcset.webp', 'http://localhost/images/fotos/jugador-baja-resolucion-360.webp 360w')
        );
});
