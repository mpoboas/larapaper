<?php

declare(strict_types=1);

use App\Models\Plugin;
use App\Models\User;
use App\Services\PluginImportService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Symfony\Component\Yaml\Yaml;

beforeEach(function (): void {
    Cache::flush();
    config(['services.trmnl.liquid_enabled' => true]);
    Http::preventStrayRequests();
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function trmnlRecipe(int $id, string $name, string $categories, int $installs, string $publishedAt, array $overrides = []): array
{
    return array_merge([
        'id' => $id,
        'name' => $name,
        'description' => "{$name} summary",
        'published_at' => $publishedAt,
        'icon_url' => "https://example.com/{$id}.png",
        'screenshot_url' => "https://example.com/{$id}-shot.png",
        'recipe_url' => "https://trmnl.com/recipes/{$id}",
        'author_bio' => ['category' => $categories, 'description' => "<p>About {$name}</p>"],
        'custom_fields' => [
            ['keyname' => 'bio', 'field_type' => 'author_bio', 'name' => 'About'],
            ['keyname' => 'city', 'field_type' => 'string', 'name' => 'City'],
        ],
        'stats' => ['installs' => $installs, 'forks' => 1],
    ], $overrides);
}

function fakeTrmnlCatalog(): void
{
    $base = config('services.trmnl.base_url');

    Http::fake([
        $base.'/recipes.json*' => fn (Request $request) => (int) $request['page'] === 1
            ? Http::response([
                'data' => [
                    trmnlRecipe(1, 'Weather Glance', 'environment,custom', 50, '2025-01-01T00:00:00Z'),
                    trmnlRecipe(2, 'Simple Calendar', 'calendar', 300, '2025-06-01T00:00:00Z'),
                ],
                'next_page_url' => '/recipes.json?page=2',
            ])
            : Http::response([
                'data' => [
                    trmnlRecipe(3, 'Rain Radar', 'environment', 10, '2026-02-01T00:00:00Z', ['screenshot_url' => null]),
                ],
                'next_page_url' => null,
            ]),
    ]);
}

function visibleNames($component): array
{
    return collect($component->instance()->results->items())->pluck('name')->all();
}

it('loads every page of the TRMNL catalog and sorts by installs by default', function (): void {
    fakeTrmnlCatalog();
    $this->actingAs(User::factory()->create());

    $component = Livewire::test('catalog.browse')
        ->assertSee('Recipe Catalog');

    expect($component->instance()->results->total())->toBe(3)
        ->and(visibleNames($component))->toBe(['Simple Calendar', 'Weather Glance', 'Rain Radar']);
});

it('filters by search across name, description and categories', function (): void {
    fakeTrmnlCatalog();
    $this->actingAs(User::factory()->create());

    $component = Livewire::test('catalog.browse')->set('search', 'calendar');
    expect(visibleNames($component))->toBe(['Simple Calendar']);

    $component->set('search', 'about rain');
    expect(visibleNames($component))->toBe(['Rain Radar']);
});

it('filters by category and lists categories with counts', function (): void {
    fakeTrmnlCatalog();
    $this->actingAs(User::factory()->create());

    $component = Livewire::test('catalog.browse');
    expect($component->instance()->categories)->toBe(['environment' => 2, 'custom' => 1, 'calendar' => 1]);

    $component->call('filterByCategory', 'environment')
        ->assertSet('category', 'environment');
    expect(visibleNames($component))->toBe(['Weather Glance', 'Rain Radar']);
});

it('sorts by newest and can hide recipes without a preview', function (): void {
    fakeTrmnlCatalog();
    $this->actingAs(User::factory()->create());

    $component = Livewire::test('catalog.browse')->set('sort', 'newest');
    expect(visibleNames($component))->toBe(['Rain Radar', 'Simple Calendar', 'Weather Glance']);

    $component->set('withScreenshotOnly', true);
    expect(visibleNames($component))->toBe(['Simple Calendar', 'Weather Glance']);
});

it('flags installed recipes and filters on them', function (): void {
    fakeTrmnlCatalog();
    $user = User::factory()->create();
    Plugin::factory()->create(['user_id' => $user->id, 'trmnlp_id' => '2', 'name' => 'Simple Calendar']);
    $this->actingAs($user);

    $component = Livewire::test('catalog.browse')->assertSee('Installed');

    $component->set('installed', 'only');
    expect(visibleNames($component))->toBe(['Simple Calendar']);

    $component->set('installed', 'hide');
    expect(visibleNames($component))->toBe(['Weather Glance', 'Rain Radar']);
});

it('paginates results and keeps filters in the query string', function (): void {
    $base = config('services.trmnl.base_url');
    $recipes = collect(range(1, 30))->map(fn (int $i): array => trmnlRecipe($i, sprintf('Recipe %02d', $i), 'news', 100 - $i, '2025-01-01T00:00:00Z'))->all();
    Http::fake([$base.'/recipes.json*' => Http::response(['data' => $recipes, 'next_page_url' => null])]);
    $this->actingAs(User::factory()->create());

    $component = Livewire::withQueryParams(['q' => 'recipe', 'page' => 2])->test('catalog.browse')
        ->assertSet('search', 'recipe');

    expect($component->instance()->results->currentPage())->toBe(2)
        ->and(visibleNames($component))->toBe(['Recipe 25', 'Recipe 26', 'Recipe 27', 'Recipe 28', 'Recipe 29', 'Recipe 30']);
});

it('opens a preview with the settings the recipe needs', function (): void {
    fakeTrmnlCatalog();
    $this->actingAs(User::factory()->create());

    Livewire::test('catalog.browse')
        ->call('openPreview', '1')
        ->assertSet('previewId', '1')
        ->assertSee('Settings you will fill in')
        ->assertSee('City')
        ->assertSee('View on TRMNL');
});

it('installs a TRMNL recipe from its archive URL', function (): void {
    fakeTrmnlCatalog();
    $user = User::factory()->create();
    $this->actingAs($user);

    $this->mock(PluginImportService::class)
        ->shouldReceive('importFromUrl')
        ->once()
        ->withArgs(fn (string $url): bool => $url === config('services.trmnl.base_url').'/api/plugin_settings/2/archive')
        ->andReturnUsing(fn (): Plugin => Plugin::factory()->create(['user_id' => $user->id, 'trmnlp_id' => '2', 'name' => 'Simple Calendar']));

    Livewire::test('catalog.browse')
        ->call('install', '2')
        ->assertDispatched('plugin-installed')
        ->assertDispatched('toast-show')
        ->assertSee('Install again');
});

it('browses and installs from the community catalog', function (): void {
    Http::fake([
        config('app.catalog_url') => Http::response(Yaml::dump([
            'zebra' => [
                'name' => 'Zebra Clock',
                'author' => ['github' => 'alice'],
                'license' => 'MIT',
                'trmnlp' => ['id' => 'z-1', 'repo' => 'https://github.com/alice/zebra', 'zip_url' => 'https://github.com/alice/zebra.zip'],
                'byos' => ['byos_laravel' => ['compatibility' => true]],
                'author_bio' => ['description' => 'Stripes'],
            ],
            'apple' => [
                'name' => 'Apple Quotes',
                'author' => ['github' => 'bob'],
                'trmnlp' => ['id' => 'a-1', 'zip_url' => 'https://github.com/bob/apple.zip'],
                'byos' => ['byos_laravel' => ['compatibility' => true]],
            ],
            'broken' => [
                'name' => 'Incompatible',
                'byos' => ['byos_laravel' => ['compatibility' => false]],
            ],
        ])),
    ]);
    $user = User::factory()->create();
    $this->actingAs($user);

    $this->mock(PluginImportService::class)
        ->shouldReceive('importFromUrl')
        ->once()
        ->withArgs(fn (string $url): bool => $url === 'https://github.com/alice/zebra.zip')
        ->andReturnUsing(fn (): Plugin => Plugin::factory()->create(['user_id' => $user->id, 'name' => 'Zebra Clock']));

    $component = Livewire::withQueryParams(['source' => 'oss'])->test('catalog.browse')
        ->assertSee('Recipes are not reviewed')
        ->assertDontSee('Incompatible');

    expect($component->instance()->results->total())->toBe(2)
        ->and(visibleNames($component))->toBe(['Apple Quotes', 'Zebra Clock']);

    $component->set('sort', 'name_desc');
    expect(visibleNames($component))->toBe(['Zebra Clock', 'Apple Quotes']);

    $component->call('install', 'zebra')->assertDispatched('plugin-installed');
});

it('only offers the community catalog when TRMNL liquid rendering is disabled', function (): void {
    config(['services.trmnl.liquid_enabled' => false]);
    Http::fake([config('app.catalog_url') => Http::response('')]);
    $this->actingAs(User::factory()->create());

    Livewire::withQueryParams(['source' => 'trmnl'])->test('catalog.browse')
        ->assertSet('source', 'oss')
        ->assertDontSee('Public recipes shared by the TRMNL community');
});

it('is reachable from the plugins page', function (): void {
    $this->actingAs(User::factory()->create());

    $this->get(route('plugins.index'))
        ->assertOk()
        ->assertSee('Browse catalog')
        ->assertSee(route('plugins.catalog', ['source' => 'oss']), false);

    Http::fake([config('app.catalog_url') => Http::response(''), config('services.trmnl.base_url').'/*' => Http::response(['data' => []])]);

    $this->get(route('plugins.catalog'))->assertOk()->assertSee('Recipe Catalog');
});
