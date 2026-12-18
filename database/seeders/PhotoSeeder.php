<?php

namespace Database\Seeders;

use App\Enums\PhotoCategory;
use App\Models\Photo;
use App\Support\ResponsiveImages;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * The club's gallery photos, from the catalog docs/design/fotos.md (file,
 * category, alt and title in English and Spanish), in its order.
 *
 * - The photos the home uses in fixed places (SITE_PHOTOS) are not gallery photos.
 * - New photos start without the parents' media release: they only show in the
 *   local preview (config/images.php) until it is granted. Running the seeder
 *   again updates the texts but never takes a granted release away.
 * - Rows without generated versions (php artisan images:responsive) are skipped.
 * - The prototype's sample photos (images/gallery/…) are removed.
 */
class PhotoSeeder extends Seeder
{
    /**
     * Used by the hero, the coach cards, the category panels and the FAQ.
     */
    public const array SITE_PHOTOS = [
        'hero-jugador-sonriente',
        'christian-tiniaco',
        'entreno-pequenos',
        'entreno-pequenos-2',
        'entreno-conduccion',
        'partido-ataque',
        'partido-duelo',
        'equipo-pina',
    ];

    public function run(ResponsiveImages $images): void
    {
        Photo::query()->where('image', 'like', 'images/gallery/%')->delete();

        foreach (array_values($this->catalog()) as $order => $row) {
            $name = $row['file'];

            if (in_array($name, self::SITE_PHOTOS, true)) {
                continue;
            }

            if (! $images->has($name)) {
                $this->command?->warn("Skipped {$name}: no generated versions (missing file or images:responsive not run).");

                continue;
            }

            $image = $images->get($name);
            $photo = Photo::query()->firstOrNew(['image' => $name]);

            $photo->fill([
                'category' => $row['category'],
                'title' => $row['title'],
                'alt' => $row['alt'],
                'width' => $image['width'],
                'height' => $image['height'],
                'sort_order' => $order,
            ]);

            if (! $photo->exists) {
                $photo->has_media_release = false;
            }

            $photo->save();
        }
    }

    /**
     * The rows of the catalog table, read by their column headings.
     *
     * @return list<array{file: string, category: PhotoCategory, alt: array{en: string, es: string}, title: array{en: string, es: string}}>
     */
    private function catalog(): array
    {
        $path = base_path('docs/design/fotos.md');
        $lines = array_values(array_filter(
            explode("\n", File::get($path)),
            fn (string $line): bool => str_starts_with($line, '|') && ! str_starts_with($line, '|---'),
        ));

        $cells = fn (string $line): array => array_map('trim', array_slice(explode('|', $line), 1, -1));
        $columns = array_flip($cells(array_shift($lines)));

        foreach (['Archivo', 'Categoría', 'Alt (EN)', 'Alt (ES)', 'Título (EN)', 'Título (ES)'] as $heading) {
            if (! isset($columns[$heading])) {
                throw new RuntimeException("The column \"{$heading}\" is missing in {$path}.");
            }
        }

        return array_map(function (string $line) use ($cells, $columns): array {
            $row = $cells($line);

            return [
                'file' => pathinfo($row[$columns['Archivo']], PATHINFO_FILENAME),
                'category' => PhotoCategory::from($row[$columns['Categoría']]),
                'alt' => ['en' => $row[$columns['Alt (EN)']], 'es' => $row[$columns['Alt (ES)']]],
                'title' => ['en' => $row[$columns['Título (EN)']], 'es' => $row[$columns['Título (ES)']]],
            ];
        }, $lines);
    }
}
