<?php

namespace App\Http\Controllers;

use App\Enums\PhotoCategory;
use App\Models\Photo;
use Inertia\Inertia;
use Inertia\Response;

class GalleryController extends Controller
{
    /**
     * The /gallery page (docs/design/home-interacciones.md, "Página /gallery"): every
     * photo with the parents' media release (Photo::visible, which in the local
     * preview also shows the others), in display order, and the filter tabs that
     * have photos (in the order of PhotoCategory). Thumbnail-only photos are left
     * out: the wall and the viewer show photos bigger than they may be.
     */
    public function __invoke(): Response
    {
        $photos = Photo::query()->visible()->get()
            ->map(fn (Photo $photo): array => $photo->toCard())
            ->reject(fn (array $card): bool => $card['image']['thumbnailOnly'])
            ->values();
        $used = $photos->pluck('category')->unique();

        return Inertia::render('Gallery', [
            'photos' => $photos->all(),
            'categories' => collect(PhotoCategory::cases())
                ->filter(fn (PhotoCategory $category): bool => $used->contains($category->value))
                ->map(fn (PhotoCategory $category): string => $category->value)
                ->values()
                ->all(),
        ]);
    }
}
