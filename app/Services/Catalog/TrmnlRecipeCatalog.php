<?php

namespace App\Services\Catalog;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Stevebauman\Purify\Facades\Purify;
use Throwable;

/**
 * The full TRMNL public recipe catalog, fetched page by page and cached, so the
 * catalog page can search, filter by category and sort locally — the upstream API
 * only offers a few sort orders and plain-text search.
 */
class TrmnlRecipeCatalog
{
    public const CACHE_KEY = 'trmnl_recipe_catalog_v1';

    private const CACHE_SECONDS = 43200;

    private const PER_PAGE = 100;

    private const MAX_PAGES = 50;

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, function (): array {
            try {
                return $this->fetchAll();
            } catch (Throwable $e) {
                Log::error('TRMNL catalog load error: '.$e->getMessage());

                return [];
            }
        });
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchAll(): array
    {
        $recipes = [];

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $response = Http::timeout(15)->get(config('services.trmnl.base_url').'/recipes.json', [
                'sort-by' => 'newest',
                'per_page' => self::PER_PAGE,
                'page' => $page,
            ]);

            if (! $response->successful()) {
                throw new RuntimeException("Failed to fetch TRMNL recipes page {$page} (HTTP {$response->status()})");
            }

            foreach ($response->json('data') ?? [] as $item) {
                if (isset($item['id'])) {
                    $recipes[(string) $item['id']] = $this->map($item);
                }
            }

            if (empty($response->json('next_page_url'))) {
                break;
            }
        }

        return array_values($recipes);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    public function map(array $item): array
    {
        $categories = collect(explode(',', (string) data_get($item, 'author_bio.category', '')))
            ->map(fn (string $category): string => mb_strtolower(mb_trim($category)))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $settings = collect($item['custom_fields'] ?? [])
            ->filter(fn ($field): bool => is_array($field) && ($field['field_type'] ?? null) !== 'author_bio')
            ->map(fn (array $field): string => (string) ($field['name'] ?? $field['keyname'] ?? ''))
            ->filter()
            ->values()
            ->all();

        return [
            'id' => (string) $item['id'],
            'name' => (string) ($item['name'] ?? 'Untitled'),
            'summary' => (string) ($item['description'] ?? ''),
            'description' => Purify::clean((string) data_get($item, 'author_bio.description', '')),
            'categories' => $categories,
            'settings' => $settings,
            'icon_url' => $item['icon_url'] ?? null,
            'screenshot_url' => $item['screenshot_url'] ?? null,
            'detail_url' => $item['recipe_url'] ?? config('services.trmnl.base_url').'/recipes/'.$item['id'],
            'installs' => (int) data_get($item, 'stats.installs', 0),
            'forks' => (int) data_get($item, 'stats.forks', 0),
            'published_at' => $item['published_at'] ?? null,
        ];
    }
}
