<?php

use App\Enums\PhotoCategory;
use App\Http\Controllers\HomeController;
use App\Models\Photo;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Home props of the "Associated leagues and partners" strip and the gallery.
 */
test('the gallery only gets photos with the parents media release, in order, up to the limit', function () {
    Photo::factory()->withoutMediaRelease()->create(['sort_order' => 0, 'title' => ['en' => 'Hidden', 'es' => 'Oculta']]);
    Photo::factory()->create(['sort_order' => 2, 'title' => ['en' => 'Second', 'es' => 'Segunda']]);
    Photo::factory()->create([
        'sort_order' => 1,
        'category' => PhotoCategory::Champions,
        'title' => ['en' => 'First', 'es' => 'Primera'],
        'alt' => ['en' => 'Players with the cup', 'es' => 'Jugadores con la copa'],
        'image' => 'campeones-equipo-trofeo',
    ]);
    Photo::factory()->count(HomeController::GALLERY_LIMIT)->create(['sort_order' => 5]);

    $this->get('/')
        ->assertInertia(fn (Assert $page) => $page
            ->has('galleryPhotos', HomeController::GALLERY_LIMIT)
            ->where('galleryPhotos.0.title', 'First')
            ->where('galleryPhotos.0.alt', 'Players with the cup')
            ->where('galleryPhotos.0.category', 'champions')
            ->where('galleryPhotos.0.image.src', 'http://localhost/images/fotos/campeones-equipo-trofeo-800.webp')
            ->where('galleryPhotos.0.image.srcset.avif', 'http://localhost/images/fotos/campeones-equipo-trofeo-480.avif 480w, http://localhost/images/fotos/campeones-equipo-trofeo-800.avif 800w, http://localhost/images/fotos/campeones-equipo-trofeo-1200.avif 1200w, http://localhost/images/fotos/campeones-equipo-trofeo-1920.avif 1920w')
            ->where('galleryPhotos.0.width', 1920)
            ->where('galleryPhotos.0.height', 1440)
            ->where('galleryPhotos.1.title', 'Second')
        );
});

test('the photo texts follow the locale', function () {
    Photo::factory()->create(['alt' => ['en' => 'Players with the cup', 'es' => 'Jugadores con la copa']]);

    $this->get('/es')
        ->assertInertia(fn (Assert $page) => $page->where('galleryPhotos.0.alt', 'Jugadores con la copa'));
});

test('without published photos the gallery gets none', function () {
    Photo::factory()->withoutMediaRelease()->count(3)->create();

    $this->get('/')
        ->assertInertia(fn (Assert $page) => $page->where('galleryPhotos', []));
});

test('every page shares the league crests, which link to their Instagram', function (string $url) {
    $this->get($url)
        ->assertInertia(fn (Assert $page) => $page
            ->where('leagues', [
                ['slug' => 'liga-interamericana', 'name' => 'Liga Interamericana', 'url' => 'https://www.instagram.com/ligainteramericana/'],
                ['slug' => 'gysl', 'name' => 'Gwinnett Youth Soccer League', 'url' => 'https://www.instagram.com/gwinnettfutbol/'],
            ])
            ->where('partners.0.name', 'Joma')
            ->where('partners.1.name', 'CER')
        );
})->with(['/', '/es']);
