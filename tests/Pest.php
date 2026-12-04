<?php

use App\Support\TrainingCalendar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', 'Browser');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * A complete, valid submission (paid plan unless $freeTrial).
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function registrationData(bool $freeTrial = false, array $overrides = []): array
{
    $data = [
        'players' => [
            ['first_name' => 'Mateo', 'last_name' => 'García', 'date_of_birth' => '2017-05-10', 'gender' => 'boy', 'medical_notes' => 'Asthma inhaler in the bag', 'needs_uniform' => true, 'shirt_size' => 'YM'],
            ['first_name' => 'Lucía', 'last_name' => 'García', 'date_of_birth' => '2020-02-01', 'gender' => 'girl', 'medical_notes' => '', 'needs_uniform' => false, 'shirt_size' => ''],
        ],
        'guardian' => ['first_name' => 'Ana', 'last_name' => 'García', 'relationship' => 'mother', 'email' => 'ana@example.com', 'phone' => '(404) 555-0123'],
        'address' => ['street' => '123 Oak St', 'city' => 'Snellville', 'state' => 'ga', 'zip' => '30078'],
        'second_guardian' => ['name' => '', 'email' => '', 'phone' => ''],
        'emergency' => ['name' => 'Rosa López', 'relationship' => 'Aunt', 'phone' => '404-555-0199'],
        'media_release' => 'no',
        'accepts_liability_waiver' => true,
        'accepts_terms' => true,
        'signature_name' => 'Ana García',
        'marketing_opt_in' => false,
        'website' => '',
    ];

    if ($freeTrial) {
        $data['preferred_training_date'] = TrainingCalendar::upcoming()[0]->toDateString();
    } else {
        $data['plan'] = 'annual';
        $data['accepts_refund_policy'] = true;
    }

    return array_replace_recursive($data, $overrides);
}

/**
 * Registers /styleguide, which only exists in the local environment, for browser tests.
 */
function registerStyleguideRoute(): void
{
    app()->detectEnvironment(fn (): string => 'local');
    Route::middleware('web')->group(base_path('routes/web.php'));
    Route::getRoutes()->refreshNameLookups();
}

/**
 * Opens /styleguide and waits until Vue has mounted the CTAs and the fonts are in.
 *
 * @param  array<string, mixed>  $options  Playwright browser-context options.
 */
function visitStyleguideAndWaitForCtas(array $options): mixed
{
    $page = visit('/styleguide', $options);

    $page->script(<<<'JS'
        async () => {
            while (!document.querySelector('.gw-cta')) {
                await new Promise((resolve) => setTimeout(resolve, 50));
            }
            await document.fonts.ready;
        }
    JS);

    return $page;
}

/**
 * Opens the home page and waits until Vue has mounted the hero.
 *
 * @param  array<string, mixed>  $options  Playwright browser-context options.
 */
function visitHome(array $options = [], string $url = '/'): mixed
{
    $page = visit($url, $options);

    $page->script(<<<'JS'
        async () => {
            while (!document.querySelector('[data-test="hero"]')) {
                await new Promise((resolve) => setTimeout(resolve, 50));
            }
            await document.fonts.ready;
        }
    JS);

    return $page;
}
