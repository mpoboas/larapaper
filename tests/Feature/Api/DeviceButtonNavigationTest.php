<?php

declare(strict_types=1);

use App\Models\Device;
use App\Models\Playlist;
use App\Models\PlaylistItem;
use App\Models\Plugin;
use App\Services\ImageGenerationService;
use Bnussbau\EpaperPipeline\EpaperPipeline;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    EpaperPipeline::fake();
    Storage::fake('public');
    Storage::disk('public')->makeDirectory('images/generated');
});

/**
 * A device with a three-item playlist whose plugins already have cached images,
 * so each /api/display call just picks an item without rendering.
 *
 * @return array{device: Device, items: array<int, PlaylistItem>}
 */
function buttonNavigationSetup(): array
{
    $device = Device::factory()->create([
        'mac_address' => '66:11:22:33:44:01',
        'api_key' => 'button-nav-key',
        'proxy_cloud' => false,
    ]);

    $playlist = Playlist::factory()->create([
        'device_id' => $device->id,
        'is_active' => true,
        'weekdays' => null,
        'active_from' => null,
        'active_until' => null,
    ]);

    $items = [];
    foreach ([1, 2, 3] as $order) {
        $image = "button-nav-image-{$order}";
        Storage::disk('public')->put("images/generated/{$image}.png", "image {$order}");

        $plugin = Plugin::factory()->create([
            'name' => "Button Plugin {$order}",
            'data_strategy' => 'static',
            'data_stale_minutes' => 60,
            'data_payload_updated_at' => now(),
            'current_image' => $image,
            'current_image_metadata' => ImageGenerationService::buildImageMetadataFromDevice($device),
        ]);

        $items[$order] = PlaylistItem::factory()->create([
            'playlist_id' => $playlist->id,
            'plugin_id' => $plugin->id,
            'order' => $order,
            'is_active' => true,
            'last_displayed_at' => null,
        ]);
    }

    return ['device' => $device, 'items' => $items];
}

function displayWithButton(Device $device, ?string $button): string
{
    $headers = [
        'id' => $device->mac_address,
        'access-token' => $device->api_key,
        'fw-version' => '1.8.20',
    ];

    if ($button !== null) {
        $headers['button'] = $button;
    }

    // last_displayed_at drives rotation; keep calls a second apart so they never tie
    test()->travel(1)->seconds();
    // withHeaders() persists across requests in a test; start clean so a previous button doesn't leak
    test()->flushHeaders()->withHeaders($headers)->get('/api/display')->assertOk();

    return (string) $device->fresh()->current_screen_image;
}

test('without a button header the playlist advances as before', function (): void {
    ['device' => $device] = buttonNavigationSetup();

    expect(displayWithButton($device, null))->toBe('button-nav-image-1')
        ->and(displayWithButton($device, null))->toBe('button-nav-image-2')
        ->and(displayWithButton($device, 'next'))->toBe('button-nav-image-3')
        ->and(displayWithButton($device, 'next'))->toBe('button-nav-image-1');
});

test('back button steps to the previous playlist item and wraps around', function (): void {
    ['device' => $device] = buttonNavigationSetup();

    expect(displayWithButton($device, null))->toBe('button-nav-image-1');
    expect(displayWithButton($device, null))->toBe('button-nav-image-2');
    expect(displayWithButton($device, 'back'))->toBe('button-nav-image-1');
    expect(displayWithButton($device, 'back'))->toBe('button-nav-image-3');
    expect(displayWithButton($device, 'next'))->toBe('button-nav-image-1');
});

test('refresh button re-shows the current item without advancing', function (): void {
    ['device' => $device] = buttonNavigationSetup();

    expect(displayWithButton($device, null))->toBe('button-nav-image-1');
    expect(displayWithButton($device, null))->toBe('button-nav-image-2');
    expect(displayWithButton($device, 'refresh'))->toBe('button-nav-image-2')
        ->and(displayWithButton($device, 'REFRESH'))->toBe('button-nav-image-2');
    expect(displayWithButton($device, null))->toBe('button-nav-image-3');
});

test('unknown button values fall back to advancing', function (): void {
    ['device' => $device] = buttonNavigationSetup();

    expect(displayWithButton($device, 'sideways'))->toBe('button-nav-image-1')
        ->and(displayWithButton($device, 'sideways'))->toBe('button-nav-image-2');
});
