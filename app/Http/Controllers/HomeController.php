<?php

namespace App\Http\Controllers;

use App\Models\Faq;
use App\Models\Photo;
use App\Support\HomePricing;
use App\Support\ResponsiveImages;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class HomeController extends Controller
{
    /**
     * At most this many photos in the home's cursor trail.
     */
    public const int GALLERY_LIMIT = 30;

    /**
     * Home page. In the local environment, ?intro=1 plays the brand intro even
     * when it was already seen in this session, to review it. `pricing` carries
     * the plan prices and the "When do you join?" calendar (config/billing.php);
     * `images` the photos the home shows in fixed places (resources/images/fotos;
     * their alternative texts are in lang/{locale}/home.php);
     * `galleryPhotos` the gallery photos (Photo::visible: with the parents' media
     * release, or all of them in the local preview), for the cursor trail;
     * `partners` for the "Associated leagues and partners" strip (the leagues are
     * shared with every page);
     * `faqs` the published questions marked for the home (at most 6).
     */
    public function __invoke(Request $request, HomePricing $pricing, ResponsiveImages $images): Response
    {
        return Inertia::render('Home', [
            'forceIntro' => app()->isLocal() && $request->boolean('intro'),
            'pricing' => $pricing->toArray(),
            'images' => [
                'hero' => $images->get('hero-jugador-sonriente'),
                'coachThumbnail' => $images->get('christian-tiniaco'),
                'coach' => $images->get('christian-tiniaco'),
                'categories' => [
                    'U6' => $images->get('entreno-pequenos'),
                    'U8' => $images->get('entreno-pequenos-2'),
                    'U10' => $images->get('entreno-conduccion'),
                    'U12' => $images->get('partido-ataque'),
                    'U14' => $images->get('partido-duelo'),
                ],
                'faq' => $images->get('equipo-pina'),
            ],
            'galleryPhotos' => Photo::query()->visible()->limit(self::GALLERY_LIMIT)->get()
                ->map(fn (Photo $photo): array => $photo->toCard())
                ->all(),
            'partners' => config('club.partners'),
            'faqs' => Faq::query()->published()->where('show_on_home', true)->limit(6)->get()
                ->map(fn (Faq $faq): array => $faq->toItem())
                ->all(),
        ]);
    }
}
