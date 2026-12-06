<?php

use App\Models\Plugin;
use App\Services\Catalog\OssRecipeCatalog;
use App\Services\Catalog\TrmnlRecipeCatalog;
use App\Services\PluginImportService;
use App\Settings\CatalogSettings;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    public const PER_PAGE = 24;

    /** Which catalog is shown: the TRMNL public recipes or the community (OSS) catalog. */
    #[Url(except: 'trmnl')]
    public string $source = 'trmnl';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $category = '';

    #[Url(except: '')]
    public string $sort = '';

    /** '' shows everything, 'hide' hides recipes already installed, 'only' shows just those. */
    #[Url(except: '')]
    public string $installed = '';

    #[Url(as: 'screenshots', except: false)]
    public bool $withScreenshotOnly = false;

    public string $previewId = '';

    public bool $ossWarningDismissed = false;

    public function mount(CatalogSettings $catalogSettings): void
    {
        $this->ossWarningDismissed = $catalogSettings->oss_3rd_party_warning_dismissed;

        if (! in_array($this->source, $this->availableSources(), true)) {
            $this->source = $this->availableSources()[0];
        }

        if (! array_key_exists($this->sort, $this->sortOptions())) {
            $this->sort = '';
        }
    }

    /**
     * @return list<string>
     */
    public function availableSources(): array
    {
        return config('services.trmnl.liquid_enabled') ? ['trmnl', 'oss'] : ['oss'];
    }

    /**
     * @return array<string, string>
     */
    public function sortOptions(): array
    {
        return $this->source === 'trmnl'
            ? ['popular' => 'Most installed', 'newest' => 'Newest', 'oldest' => 'Oldest', 'forks' => 'Most forked', 'name' => 'Name (A–Z)']
            : ['name' => 'Name (A–Z)', 'name_desc' => 'Name (Z–A)', 'author' => 'Author'];
    }

    private function effectiveSort(): string
    {
        return $this->sort !== '' ? $this->sort : array_key_first($this->sortOptions());
    }

    public function updated(string $property): void
    {
        if ($property === 'source') {
            if (! in_array($this->source, $this->availableSources(), true)) {
                $this->source = $this->availableSources()[0];
            }
            $this->category = '';
            $this->sort = '';
            $this->previewId = '';
        }

        if (in_array($property, ['source', 'search', 'category', 'sort', 'installed', 'withScreenshotOnly'], true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'category', 'sort', 'installed', 'withScreenshotOnly']);
        $this->resetPage();
    }

    public function filterByCategory(string $category): void
    {
        $this->category = $category;
        $this->previewId = '';
        $this->resetPage();
    }

    /**
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function catalog(): array
    {
        return $this->source === 'trmnl'
            ? app(TrmnlRecipeCatalog::class)->all()
            : app(OssRecipeCatalog::class)->all();
    }

    /**
     * trmnlp ids of the recipes this user already has, to flag catalog entries as installed.
     *
     * @return array<string, true>
     */
    #[Computed]
    public function installedIds(): array
    {
        return Plugin::query()
            ->where('user_id', auth()->id())
            ->whereNotNull('trmnlp_id')
            ->pluck('trmnlp_id')
            ->mapWithKeys(fn ($id): array => [(string) $id => true])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $recipe
     */
    public function isInstalled(array $recipe): bool
    {
        $id = $this->source === 'trmnl' ? $recipe['id'] : ($recipe['trmnlp_id'] ?? null);

        return $id !== null && isset($this->installedIds[(string) $id]);
    }

    /**
     * Categories present in the TRMNL catalog, most common first.
     *
     * @return array<string, int>
     */
    #[Computed]
    public function categories(): array
    {
        if ($this->source !== 'trmnl') {
            return [];
        }

        return collect($this->catalog)
            ->flatMap(fn (array $recipe): array => $recipe['categories'] ?? [])
            ->countBy()
            ->sortDesc()
            ->all();
    }

    #[Computed]
    public function results(): LengthAwarePaginator
    {
        $filtered = $this->filtered();
        $page = max(1, $this->getPage());
        $lastPage = max(1, (int) ceil($filtered->count() / self::PER_PAGE));
        $page = min($page, $lastPage);

        return new LengthAwarePaginator(
            $filtered->forPage($page, self::PER_PAGE)->values(),
            $filtered->count(),
            self::PER_PAGE,
            $page,
        );
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function filtered(): Collection
    {
        $terms = collect(preg_split('/\s+/', mb_strtolower(mb_trim($this->search))) ?: [])->filter();

        $recipes = collect($this->catalog)
            ->when($terms->isNotEmpty(), fn (Collection $recipes): Collection => $recipes->filter(function (array $recipe) use ($terms): bool {
                $haystack = mb_strtolower(implode(' ', [
                    $recipe['name'] ?? '',
                    $recipe['summary'] ?? '',
                    strip_tags((string) ($recipe['description'] ?? '')),
                    $recipe['author'] ?? '',
                    implode(' ', $recipe['categories'] ?? []),
                ]));

                return $terms->every(fn (string $term): bool => str_contains($haystack, $term));
            }))
            ->when($this->category !== '', fn (Collection $recipes): Collection => $recipes->filter(
                fn (array $recipe): bool => in_array($this->category, $recipe['categories'] ?? [], true)
            ))
            ->when($this->withScreenshotOnly, fn (Collection $recipes): Collection => $recipes->filter(
                fn (array $recipe): bool => ! empty($recipe['screenshot_url'])
            ))
            ->when($this->installed === 'hide', fn (Collection $recipes): Collection => $recipes->reject(
                fn (array $recipe): bool => $this->isInstalled($recipe)
            ))
            ->when($this->installed === 'only', fn (Collection $recipes): Collection => $recipes->filter(
                fn (array $recipe): bool => $this->isInstalled($recipe)
            ));

        return match ($this->effectiveSort()) {
            'popular' => $recipes->sortByDesc('installs'),
            'forks' => $recipes->sortByDesc('forks'),
            'newest' => $recipes->sortByDesc(fn (array $recipe): string => (string) ($recipe['published_at'] ?? '')),
            'oldest' => $recipes->sortBy(fn (array $recipe): string => (string) ($recipe['published_at'] ?? '9999')),
            'name_desc' => $recipes->sortByDesc('name', SORT_NATURAL | SORT_FLAG_CASE),
            'author' => $recipes->sortBy(fn (array $recipe): string => mb_strtolower((string) ($recipe['author'] ?? '~')).' '.mb_strtolower($recipe['name'])),
            default => $recipes->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE),
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function preview(): ?array
    {
        if ($this->previewId === '') {
            return null;
        }

        return collect($this->catalog)->firstWhere('id', $this->previewId);
    }

    public function openPreview(string $id): void
    {
        $this->previewId = $id;
        Flux::modal('catalog-recipe-preview')->show();
    }

    public function install(string $id, PluginImportService $pluginImportService): void
    {
        abort_unless(auth()->user() !== null, 403);

        $recipe = collect($this->catalog)->firstWhere('id', $id);

        if (! $recipe) {
            Flux::toast(variant: 'danger', text: 'Recipe not found in the catalog.');

            return;
        }

        try {
            if ($this->source === 'trmnl') {
                $plugin = $pluginImportService->importFromUrl(
                    config('services.trmnl.base_url')."/api/plugin_settings/{$id}/archive",
                    auth()->user(),
                    null,
                    config('services.trmnl.liquid_enabled') ? 'trmnl-liquid' : null,
                    $recipe['icon_url'] ?? null,
                    allowDuplicate: true
                );
            } else {
                if (empty($recipe['zip_url'])) {
                    Flux::toast(variant: 'danger', text: 'This recipe has no download URL.');

                    return;
                }

                $plugin = $pluginImportService->importFromUrl(
                    $recipe['zip_url'],
                    auth()->user(),
                    $recipe['zip_entry_path'] ?? null,
                    config('services.trmnl.liquid_enabled') ? ($recipe['preferred_renderer'] ?? null) : null,
                    $recipe['icon_url'] ?? null,
                    allowDuplicate: true
                );
            }

            unset($this->installedIds);
            $this->dispatch('plugin-installed');

            Flux::toast(
                variant: 'success',
                heading: "\"{$plugin->name}\" installed",
                text: 'Configure it from your plugins list.',
            );
        } catch (Exception $e) {
            Log::error('Catalog install failed: '.$e->getMessage());
            Flux::toast(variant: 'danger', text: 'Error installing recipe: '.$e->getMessage());
        }
    }

    public function refreshCatalog(): void
    {
        $this->source === 'trmnl'
            ? app(TrmnlRecipeCatalog::class)->forget()
            : app(OssRecipeCatalog::class)->forget();

        unset($this->catalog, $this->categories, $this->results);
        Flux::toast(text: 'Catalog refreshed.');
    }

    public function dismissOssWarning(CatalogSettings $catalogSettings): void
    {
        abort_unless(auth()->user() !== null, 403);

        $catalogSettings->oss_3rd_party_warning_dismissed = true;
        $catalogSettings->save();

        $this->ossWarningDismissed = true;
    }
}; ?>

<div class="py-12">
    <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
        {{-- Header --}}
        <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <flux:link href="{{ route('plugins.index') }}" wire:navigate variant="subtle" class="inline-flex items-center gap-1 text-sm">
                    <flux:icon.arrow-left variant="micro" /> Plugins &amp; Recipes
                </flux:link>
                <h2 class="mt-1 text-2xl font-semibold dark:text-gray-100">Recipe Catalog</h2>
                <flux:text class="mt-1">
                    @if ($source === 'trmnl')
                        Public recipes shared by the TRMNL community on trmnl.com.
                    @else
                        Open-source recipes from the
                        <flux:link href="https://github.com/bnussbau/trmnl-recipe-catalog" target="_blank">community catalog</flux:link>,
                        checked for compatibility with LaraPaper.
                    @endif
                </flux:text>
            </div>

            @if (count($this->availableSources()) > 1)
                <flux:radio.group wire:model.live="source" variant="segmented" class="shrink-0">
                    <flux:radio value="trmnl" label="TRMNL" icon="globe-alt" />
                    <flux:radio value="oss" label="Community (OSS)" icon="code-bracket" />
                </flux:radio.group>
            @endif
        </div>

        @if ($source === 'trmnl')
            <flux:callout variant="warning" icon="beaker" class="mb-6" inline>
                <flux:callout.text>
                    Alpha: TRMNL recipes need <span class="font-mono">trmnl-liquid-cli</span> 0.3.0+, and some features
                    (non-JSON APIs, large payloads) may not work yet.
                </flux:callout.text>
            </flux:callout>
        @elseif (! $ossWarningDismissed)
            <flux:callout variant="warning" icon="exclamation-triangle" class="mb-6">
                <flux:callout.heading>Recipes are not reviewed</flux:callout.heading>
                <flux:callout.text>
                    Recipes in the OSS Catalog come from third parties and are not reviewed. They may contain malicious
                    code. Review the code in the linked Git repository before installing.
                </flux:callout.text>
                <x-slot name="controls">
                    <flux:button icon="x-mark" variant="ghost" wire:click="dismissOssWarning" />
                </x-slot>
            </flux:callout>
        @endif

        {{-- Toolbar --}}
        <div class="mb-4 flex flex-col gap-3 lg:flex-row lg:items-center">
            <div class="flex-1">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    icon="magnifying-glass"
                    clearable
                    placeholder="Search by name, description{{ $source === 'oss' ? ', author' : ', category' }}…"
                />
            </div>
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3 lg:flex lg:shrink-0">
                @if ($source === 'trmnl')
                    <flux:select wire:model.live="category" class="lg:w-48" aria-label="Category">
                        <flux:select.option value="">All categories</flux:select.option>
                        @foreach ($this->categories as $name => $count)
                            <flux:select.option value="{{ $name }}">{{ ucfirst($name) }} ({{ $count }})</flux:select.option>
                        @endforeach
                    </flux:select>
                @endif
                <flux:select wire:model.live="sort" class="lg:w-44" aria-label="Sort">
                    @foreach ($this->sortOptions() as $value => $label)
                        <flux:select.option value="{{ $loop->first ? '' : $value }}">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:select wire:model.live="installed" class="lg:w-40" aria-label="Installed">
                    <flux:select.option value="">All recipes</flux:select.option>
                    <flux:select.option value="hide">Not installed</flux:select.option>
                    <flux:select.option value="only">Installed</flux:select.option>
                </flux:select>
            </div>
        </div>

        <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-3">
                <flux:text size="sm">
                    <span class="font-medium text-zinc-800 dark:text-white">{{ number_format($this->results->total()) }}</span>
                    {{ \Illuminate\Support\Str::plural('recipe', $this->results->total()) }}
                    @if ($this->results->total() !== count($this->catalog))
                        of {{ number_format(count($this->catalog)) }}
                    @endif
                </flux:text>
                <flux:switch wire:model.live="withScreenshotOnly" label="With preview only" align="left" />
                @if ($search !== '' || $category !== '' || $sort !== '' || $installed !== '' || $withScreenshotOnly)
                    <flux:button size="xs" variant="ghost" icon="x-mark" wire:click="clearFilters">Clear filters</flux:button>
                @endif
            </div>
            <flux:tooltip content="Fetch the latest catalog (cached for 12 hours)">
                <flux:button size="xs" variant="ghost" icon="arrow-path" wire:click="refreshCatalog">Refresh catalog</flux:button>
            </flux:tooltip>
        </div>

        {{-- Results --}}
        <div wire:loading.class="opacity-60" wire:target="source,search,category,sort,installed,withScreenshotOnly,clearFilters,filterByCategory,gotoPage,nextPage,previousPage,refreshCatalog" class="transition-opacity">
            @if ($this->results->isEmpty())
                <div class="rounded-xl border border-dashed border-zinc-300 py-16 text-center dark:border-zinc-700">
                    <flux:icon name="magnifying-glass" class="mx-auto size-10 text-zinc-400" />
                    <flux:heading class="mt-3">
                        {{ count($this->catalog) === 0 ? 'The catalog could not be loaded' : 'No recipes match these filters' }}
                    </flux:heading>
                    <flux:text class="mt-1">
                        {{ count($this->catalog) === 0 ? 'Check the network connection and try "Refresh catalog".' : 'Try a different search or clear the filters.' }}
                    </flux:text>
                </div>
            @else
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                    @foreach ($this->results as $recipe)
                        @php($isInstalled = $this->isInstalled($recipe))
                        <div wire:key="recipe-{{ $source }}-{{ $recipe['id'] }}" class="group flex flex-col overflow-hidden rounded-xl border border-zinc-200 bg-white shadow-xs transition hover:border-zinc-300 hover:shadow-sm dark:border-white/10 dark:bg-white/5 dark:hover:border-white/20">
                            <button type="button" wire:click="openPreview('{{ $recipe['id'] }}')" class="relative block aspect-[5/3] w-full overflow-hidden bg-zinc-100 text-left dark:bg-zinc-800" aria-label="Preview {{ $recipe['name'] }}">
                                @if (! empty($recipe['screenshot_url']))
                                    <img src="{{ $recipe['screenshot_url'] }}" alt="" loading="lazy" decoding="async" class="size-full object-cover object-top transition duration-300 group-hover:scale-[1.02]" />
                                @else
                                    <div class="flex size-full items-center justify-center">
                                        @if (! empty($recipe['icon_url']))
                                            <img src="{{ $recipe['icon_url'] }}" alt="" loading="lazy" class="size-14 object-contain opacity-80" />
                                        @else
                                            <flux:icon name="puzzle-piece" class="size-10 text-zinc-400" />
                                        @endif
                                    </div>
                                @endif
                                @if ($isInstalled)
                                    <span class="absolute top-2 right-2"><flux:badge size="sm" color="green" icon="check">Installed</flux:badge></span>
                                @endif
                            </button>

                            <div class="flex flex-1 flex-col gap-2 p-4">
                                <div class="flex items-start gap-3">
                                    @if (! empty($recipe['icon_url']))
                                        <img src="{{ $recipe['icon_url'] }}" alt="" loading="lazy" class="mt-0.5 size-8 shrink-0 rounded-md bg-zinc-100 object-contain p-1 dark:bg-zinc-800" />
                                    @endif
                                    <div class="min-w-0">
                                        <flux:heading class="truncate" title="{{ $recipe['name'] }}">{{ $recipe['name'] }}</flux:heading>
                                        <flux:text size="sm" class="line-clamp-2">
                                            @if ($source === 'trmnl')
                                                {{ $recipe['summary'] ?: strip_tags($recipe['description']) }}
                                            @else
                                                {{ $recipe['author'] ? 'by '.$recipe['author'] : strip_tags($recipe['description']) }}
                                            @endif
                                        </flux:text>
                                    </div>
                                </div>

                                <div class="flex flex-wrap items-center gap-1.5">
                                    @foreach (array_slice($recipe['categories'] ?? [], 0, 3) as $cat)
                                        <button type="button" wire:click="filterByCategory('{{ $cat }}')">
                                            <flux:badge size="sm" :color="$category === $cat ? 'blue' : 'zinc'" class="cursor-pointer">{{ $cat }}</flux:badge>
                                        </button>
                                    @endforeach
                                    @if ($source === 'oss' && ! empty($recipe['license']))
                                        <flux:badge size="sm" color="zinc">{{ $recipe['license'] }}</flux:badge>
                                    @endif
                                </div>

                                <div class="mt-auto flex items-center justify-between gap-2 pt-2">
                                    @if ($source === 'trmnl')
                                        <flux:text size="sm" class="flex items-center gap-3 tabular-nums">
                                            <span class="inline-flex items-center gap-1" title="Installs"><flux:icon.arrow-down-tray variant="micro" /> {{ number_format($recipe['installs']) }}</span>
                                            <span class="inline-flex items-center gap-1" title="Forks"><flux:icon.square-2-stack variant="micro" /> {{ number_format($recipe['forks']) }}</span>
                                        </flux:text>
                                    @else
                                        @if (! empty($recipe['repo_url']))
                                            <flux:link href="{{ $recipe['repo_url'] }}" target="_blank" variant="subtle" class="inline-flex items-center gap-1 text-sm">
                                                <flux:icon name="github" class="size-4" /> Source
                                            </flux:link>
                                        @else
                                            <span></span>
                                        @endif
                                    @endif

                                    <div class="flex items-center gap-1">
                                        <flux:button size="sm" variant="ghost" icon="eye" wire:click="openPreview('{{ $recipe['id'] }}')" aria-label="Preview" />
                                        <flux:button size="sm" :variant="$isInstalled ? 'filled' : 'primary'" wire:click="install('{{ $recipe['id'] }}')" wire:loading.attr="disabled" wire:target="install('{{ $recipe['id'] }}')">
                                            <span wire:loading.remove wire:target="install('{{ $recipe['id'] }}')">{{ $isInstalled ? 'Install again' : 'Install' }}</span>
                                            <span wire:loading wire:target="install('{{ $recipe['id'] }}')">Installing…</span>
                                        </flux:button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>

                <div class="mt-8">
                    <flux:pagination :paginator="$this->results" scroll-to />
                </div>
            @endif
        </div>
    </div>

    {{-- Preview --}}
    <flux:modal name="catalog-recipe-preview" class="w-full max-w-4xl" @close="$wire.set('previewId', '')">
        @if ($recipe = $this->preview)
            @php($previewInstalled = $this->isInstalled($recipe))
            <div class="space-y-5">
                <div class="flex items-start gap-3 pr-8">
                    @if (! empty($recipe['icon_url']))
                        <img src="{{ $recipe['icon_url'] }}" alt="" class="size-10 shrink-0 rounded-md bg-zinc-100 object-contain p-1 dark:bg-zinc-800" />
                    @endif
                    <div class="min-w-0">
                        <flux:heading size="lg">{{ $recipe['name'] }}</flux:heading>
                        <flux:text size="sm">
                            @if ($source === 'trmnl')
                                {{ number_format($recipe['installs']) }} installs · {{ number_format($recipe['forks']) }} forks
                                @if (! empty($recipe['published_at']))
                                    · published {{ \Illuminate\Support\Carbon::parse($recipe['published_at'])->toFormattedDateString() }}
                                @endif
                            @else
                                {{ $recipe['author'] ? 'by '.$recipe['author'] : '' }} {{ $recipe['license'] ? '· '.$recipe['license'] : '' }}
                            @endif
                        </flux:text>
                    </div>
                </div>

                @if (! empty($recipe['screenshot_url']))
                    <div class="overflow-hidden rounded-lg border border-zinc-200 bg-white dark:border-white/10">
                        <img src="{{ $recipe['screenshot_url'] }}" alt="Preview of {{ $recipe['name'] }}" class="h-auto max-h-[480px] w-full object-contain" />
                    </div>
                @endif

                @if (! empty($recipe['categories']))
                    <div class="flex flex-wrap gap-1.5">
                        @foreach ($recipe['categories'] as $cat)
                            <button type="button" wire:click="filterByCategory('{{ $cat }}')" x-on:click="$flux.modal('catalog-recipe-preview').close()">
                                <flux:badge size="sm" class="cursor-pointer">{{ $cat }}</flux:badge>
                            </button>
                        @endforeach
                    </div>
                @endif

                @if (! empty($recipe['description']) || ! empty($recipe['summary']))
                    <div class="prose prose-sm max-w-none dark:prose-invert">
                        <flux:text>{!! $recipe['description'] ?: e($recipe['summary']) !!}</flux:text>
                    </div>
                @endif

                @if (! empty($recipe['settings']))
                    <div>
                        <flux:heading size="sm" class="mb-2">Settings you will fill in</flux:heading>
                        <div class="flex flex-wrap gap-1.5">
                            @foreach ($recipe['settings'] as $setting)
                                <flux:badge size="sm" color="zinc" variant="outline">{{ $setting }}</flux:badge>
                            @endforeach
                        </div>
                    </div>
                @endif

                @if (! empty($recipe['compatibility_note']))
                    <flux:callout variant="secondary" icon="information-circle" :text="$recipe['compatibility_note']" />
                @endif

                <div class="flex flex-wrap items-center justify-end gap-2 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                    @if (! empty($recipe['repo_url']))
                        <flux:button href="{{ $recipe['repo_url'] }}" target="_blank" variant="ghost" icon="code-bracket">Source</flux:button>
                    @endif
                    @if (! empty($recipe['detail_url']))
                        <flux:button href="{{ $recipe['detail_url'] }}" target="_blank" variant="ghost" icon="arrow-top-right-on-square">
                            {{ $source === 'trmnl' ? 'View on TRMNL' : 'Learn more' }}
                        </flux:button>
                    @endif
                    <flux:button variant="primary" wire:click="install('{{ $recipe['id'] }}')" wire:loading.attr="disabled" wire:target="install">
                        <span wire:loading.remove wire:target="install">{{ $previewInstalled ? 'Install again' : 'Install recipe' }}</span>
                        <span wire:loading wire:target="install">Installing…</span>
                    </flux:button>
                </div>
            </div>
        @endif
    </flux:modal>
</div>

@script
<script>
    // Remember where the catalog was left (source, filters, page) so the Plugins page can link straight back.
    const remember = () => { try { localStorage.setItem('larapaper.catalog.query', window.location.search) } catch (e) {} };
    remember();
    Livewire.hook('commit', ({ succeed }) => succeed(() => queueMicrotask(remember)));
</script>
@endscript
