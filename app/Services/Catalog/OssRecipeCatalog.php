<?php

namespace App\Services\Catalog;

use Exception;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Stevebauman\Purify\Facades\Purify;
use Symfony\Component\Yaml\Yaml;

/**
 * Community (OSS) recipe catalog from the trmnl-recipe-catalog YAML, limited to
 * recipes marked compatible with this version of the app.
 */
class OssRecipeCatalog
{
    public const CACHE_KEY = 'oss_recipe_catalog_v1';

    private const CACHE_SECONDS = 43200;

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, function (): array {
            try {
                $response = Http::timeout(10)->get(config('app.catalog_url'));

                return $this->parse($response->body());
            } catch (Exception $e) {
                Log::error('Failed to load catalog from URL: '.$e->getMessage());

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
    public function parse(string $yaml): array
    {
        $catalog = Yaml::parse($yaml);

        if (! is_array($catalog)) {
            return [];
        }

        $currentVersion = config('app.version');

        return collect($catalog)
            ->filter(function ($plugin) use ($currentVersion): bool {
                if (! is_array($plugin) || ! Arr::get($plugin, 'byos.byos_laravel.compatibility', false)) {
                    return false;
                }

                $minVersion = Arr::get($plugin, 'byos.byos_laravel.min_version');

                return ! ($minVersion && $currentVersion && version_compare($currentVersion, $minVersion, '<'));
            })
            ->map(fn (array $plugin, $key): array => [
                'id' => (string) $key,
                'trmnlp_id' => Arr::get($plugin, 'trmnlp.id') !== null ? (string) Arr::get($plugin, 'trmnlp.id') : null,
                'name' => (string) Arr::get($plugin, 'name', 'Unknown Plugin'),
                'description' => Purify::clean((string) Arr::get($plugin, 'author_bio.description', '')),
                'author' => Arr::get($plugin, 'author.github') ?? Arr::get($plugin, 'author.name'),
                'github' => Arr::get($plugin, 'author.github'),
                'license' => Arr::get($plugin, 'license'),
                'zip_url' => Arr::get($plugin, 'trmnlp.zip_url'),
                'zip_entry_path' => Arr::get($plugin, 'trmnlp.zip_entry_path'),
                'repo_url' => Arr::get($plugin, 'trmnlp.repo'),
                'icon_url' => Arr::get($plugin, 'logo_url'),
                'screenshot_url' => Arr::get($plugin, 'screenshot_url'),
                'detail_url' => Arr::get($plugin, 'author_bio.learn_more_url') ?: Arr::get($plugin, 'trmnlp.repo'),
                'compatibility_note' => Arr::get($plugin, 'byos.byos_laravel.compatibility_note'),
                'preferred_renderer' => Arr::get($plugin, 'byos.byos_laravel.renderer'),
            ])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }
}
