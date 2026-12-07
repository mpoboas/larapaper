<?php

declare(strict_types=1);

use App\Models\DeviceModel;
use App\Models\DevicePalette;
use App\Models\Plugin;
use App\Models\User;
use Bnussbau\EpaperPipeline\EpaperPipeline;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function (): void {
    EpaperPipeline::fake();
    Storage::fake('public');
});

function devicePreviewSetup(): array
{
    $user = User::factory()->create();

    // DevicePaletteFactory still generates string ids; the table uses integer ids
    $palette = DevicePalette::query()->create([
        'name' => 'test-6-color',
        'source' => 'api',
        'grays' => 2,
        'colors' => ['#FF0000', '#00FF00', '#0000FF', '#FFFF00', '#000000', '#FFFFFF'],
    ]);

    $deviceModel = DeviceModel::factory()->create([
        'name' => 'test_color_panel',
        'label' => 'Test Color Panel',
        'kind' => 'byod',
        'width' => 800,
        'height' => 480,
        'mime_type' => 'image/png',
        'palette_id' => $palette->id,
    ]);

    $plugin = Plugin::factory()->create([
        'user_id' => $user->id,
        'plugin_type' => 'recipe',
        'data_strategy' => 'static',
        'markup_language' => 'liquid',
        'render_markup' => '<div class="title">Preview</div>',
    ]);

    return [$user, $deviceModel, $plugin];
}

test('the preview opens in device mode and shows the model palette', function (): void {
    [$user, $deviceModel, $plugin] = devicePreviewSetup();
    $this->actingAs($user);

    Livewire::test('plugins.recipe', ['plugin' => $plugin])
        ->set('preview_device_model_id', $deviceModel->id)
        ->assertSet('preview_mode', 'device')
        ->assertSee('On device')
        ->assertSee('As shown on')
        ->assertSee('Test Color Panel')
        ->assertSee('6 colors')
        ->assertSeeHtml('background-color: #FFFF00');
});

test('html mode renders only the markup preview', function (): void {
    [$user, $deviceModel, $plugin] = devicePreviewSetup();
    $this->actingAs($user);

    Livewire::test('plugins.recipe', ['plugin' => $plugin])
        ->set('preview_device_model_id', $deviceModel->id)
        ->set('preview_mode', 'html')
        ->call('renderPreview')
        ->assertDispatched('preview-updated')
        ->assertNotDispatched('preview-image-updated')
        ->assertSee('Raw HTML, before it is converted for');
});

test('unknown preview modes fall back to html', function (): void {
    [$user, $deviceModel, $plugin] = devicePreviewSetup();
    $this->actingAs($user);

    Livewire::test('plugins.recipe', ['plugin' => $plugin])
        ->set('preview_device_model_id', $deviceModel->id)
        ->set('preview_mode', 'bogus')
        ->assertSet('preview_mode', 'html')
        ->assertNotDispatched('preview-image-updated');
});

test('device mode follows the markup preview with the rendered device image', function (): void {
    [$user, $deviceModel, $plugin] = devicePreviewSetup();
    $this->actingAs($user);

    Livewire::test('plugins.recipe', ['plugin' => $plugin])
        ->set('preview_device_model_id', $deviceModel->id)
        ->call('renderPreview')
        ->assertDispatched('preview-updated')
        ->assertDispatched('preview-image-updated', fn (string $name, array $params): bool => str_contains($params['imageUrl'], 'storage/images/generated/'));
});
