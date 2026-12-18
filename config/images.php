<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Responsive photos
    |--------------------------------------------------------------------------
    |
    | The club's photos live in `source` (WebP, without EXIF; catalog in
    | docs/design/fotos.md). `php artisan images:responsive` writes one WebP and
    | one AVIF per width into public/`output` ({name}-{width}.webp|avif) and
    | records what it made in `manifest`, which ResponsiveImages reads to build
    | the <picture> sources. Widths larger than the original are not made: the
    | original width is used instead.
    |
    | `thumbnail_only`: photos too small to be shown big, with the largest width
    | they may have. They are never generated above it and never shown in the
    | /gallery wall or viewer.
    |
    */

    'source' => resource_path('images/fotos'),

    'output' => 'images/fotos',

    'manifest' => resource_path('images/responsive.json'),

    'widths' => [480, 800, 1200, 1920],

    'quality' => [
        'webp' => 78,
        'avif' => 55,
    ],

    'thumbnail_only' => [
        'jugador-baja-resolucion' => 360,
    ],

    /*
    |--------------------------------------------------------------------------
    | Preview of photos without the media release
    |--------------------------------------------------------------------------
    |
    | Only in the local environment: shows the gallery photos even when the
    | parents have not signed the media release, to review the design. Anywhere
    | else it is ignored and only photos with `has_media_release` are shown.
    |
    */

    'preview_unreleased' => (bool) env('PHOTOS_PREVIEW_UNRELEASED', false),

];
