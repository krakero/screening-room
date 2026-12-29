<?php

use App\Enums\TitleType;
use App\Jobs\RefreshPersonDetails;
use App\Livewire\Concerns\HasDeferredLoad;
use App\Models\Person;
use App\Models\Title;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts::app')] class extends Component
{
    use HasDeferredLoad;

    public Person $person;

    public function mount(Person $person): void
    {
        $this->person = $person;

        $this->refreshDetailsIfStale();
    }

    private function refreshDetailsIfStale(): void
    {
        $syncedAt = $this->person->details_synced_at;

        if ($syncedAt === null || $syncedAt->lt(now()->subDays(7))) {
            $this->dispatchDeferred(
                key: 'details',
                lockKey: "person-details:{$this->person->id}",
                dispatch: fn () => RefreshPersonDetails::dispatch($this->person),
            );
        }
    }

    protected function deferredIsResolved(string $key): bool
    {
        return match ($key) {
            'details' => $this->person->fresh()->details_synced_at?->timestamp
                >= $this->deferredPendingSince['details'],
            default => true,
        };
    }

    protected function onDeferredResolved(string $key): void
    {
        if ($key === 'details') {
            $this->person->refresh();
            unset($this->libraryTitles, $this->knownFor, $this->movies, $this->tvShows);
        }
    }

    public function render()
    {
        return $this->view()->title($this->person->name);
    }

    /**
     * Load all library Title rows matching this filmography in one query, keyed by
     * "movie:603" / "show:1396" so callers can look up without further queries.
     *
     * @return array<string, Title>
     */
    #[Computed]
    public function libraryTitles(): array
    {
        if (! is_array($this->person->filmography) || $this->person->filmography === []) {
            return [];
        }

        $tmdbIds = collect($this->person->filmography)
            ->pluck('tmdb_id')
            ->unique()
            ->all();

        return Title::whereIn('tmdb_id', $tmdbIds)
            ->get()
            ->keyBy(fn (Title $t) => $t->type->value.':'.$t->tmdb_id)
            ->all();
    }

    /**
     * Map TMDB filmography entry to its URL: titles.show if in library, titles.tmdb otherwise.
     * Matches on both type and tmdb_id to avoid movie/TV id collisions.
     *
     * @param  array<string, mixed>  $item
     */
    public function filmographyUrl(array $item): string
    {
        $type = ($item['media_type'] ?? null) === 'movie' ? 'movie' : 'show';
        $tmdbId = $item['tmdb_id'];
        $key = $type.':'.$tmdbId;

        $title = $this->libraryTitles[$key] ?? null;

        if ($title) {
            return route('titles.show', $title);
        }

        return route('titles.tmdb', ['type' => $type, 'tmdbId' => $tmdbId]);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    public function isInLibrary(array $item): bool
    {
        $type = ($item['media_type'] ?? null) === 'movie' ? 'movie' : 'show';

        return isset($this->libraryTitles[$type.':'.$item['tmdb_id']]);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function knownFor(): Collection
    {
        if (! is_array($this->person->filmography)) {
            return collect();
        }

        return collect($this->person->filmography)
            ->reject(fn (array $item) => $this->isSelfCredit($item))
            ->sortByDesc(fn (array $item) => $item['vote_count'] ?? 0)
            ->take(8)
            ->values();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function movies(): Collection
    {
        if (! is_array($this->person->filmography)) {
            return collect();
        }

        return collect($this->person->filmography)
            ->filter(fn (array $item) => ($item['media_type'] ?? null) === 'movie')
            ->sortBy([
                [fn (array $item) => empty($item['release_date'] ?? null), 'desc'],
                [fn (array $item) => $item['release_date'] ?? '', 'desc'],
            ])
            ->values();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function tvShows(): Collection
    {
        if (! is_array($this->person->filmography)) {
            return collect();
        }

        return collect($this->person->filmography)
            ->filter(fn (array $item) => ($item['media_type'] ?? null) === 'tv')
            ->sortBy([
                [fn (array $item) => empty($item['release_date'] ?? null), 'desc'],
                [fn (array $item) => $item['release_date'] ?? '', 'desc'],
            ])
            ->values();
    }

    /**
     * True when the character indicates an appearance as themselves (talk/award shows).
     *
     * @param  array<string, mixed>  $item
     */
    private function isSelfCredit(array $item): bool
    {
        $character = trim($item['character'] ?? '');

        return $character !== '' && (bool) preg_match('/^(Self|Himself|Herself|Themselves)\b/i', $character);
    }
}
?>

<x-page-container class="flex flex-col gap-10 py-8">
    {{-- Header --}}
    <div class="flex flex-col gap-6 sm:flex-row sm:items-start sm:gap-8">
        @php $profileUrl = $person->profileUrl('w342'); @endphp

        @if ($profileUrl)
            <img
                src="{{ $profileUrl }}"
                alt="{{ $person->name }}"
                class="h-48 w-32 shrink-0 self-start rounded-lg object-cover shadow-lg ring-1 ring-line sm:h-64 sm:w-44"
            />
        @else
            <div class="flex h-48 w-32 shrink-0 items-center justify-center rounded-lg bg-surface-raised text-3xl font-semibold text-ink-subtle shadow-lg ring-1 ring-line sm:h-64 sm:w-44">
                {{ mb_strtoupper(mb_substr($person->name, 0, 1)) }}
            </div>
        @endif

        <div class="flex flex-1 flex-col gap-3">
            <div class="flex flex-col gap-1">
                <h1 class="text-3xl font-bold text-ink sm:text-4xl">{{ $person->name }}</h1>

                @if ($person->known_for_department)
                    <p class="text-sm text-ink-muted">{{ $person->known_for_department }}</p>
                @endif
            </div>

            @if ($this->deferredPending('details'))
                <div class="flex flex-col gap-2">
                    <div class="h-3 w-48 animate-pulse rounded bg-surface-raised"></div>
                    <div class="h-3 w-32 animate-pulse rounded bg-surface-raised"></div>
                </div>
            @else
                <dl class="flex flex-col gap-1 text-sm">
                    @if ($person->birthday)
                        <div class="flex gap-2">
                            <dt class="text-ink-subtle">{{ __('Born') }}</dt>
                            <dd class="text-ink">
                                {{ $person->birthday->format('F j, Y') }}
                                @if ($person->deathday === null)
                                    <span class="text-ink-subtle">({{ __('age :age', ['age' => $person->birthday->age]) }})</span>
                                @endif
                            </dd>
                        </div>
                    @endif

                    @if ($person->deathday)
                        <div class="flex gap-2">
                            <dt class="text-ink-subtle">{{ __('Died') }}</dt>
                            <dd class="text-ink">
                                {{ $person->deathday->format('F j, Y') }}
                                @if ($person->birthday)
                                    <span class="text-ink-subtle">({{ __('age :age', ['age' => $person->birthday->diffInYears($person->deathday)]) }})</span>
                                @endif
                            </dd>
                        </div>
                    @endif

                    @if ($person->place_of_birth)
                        <div class="flex gap-2">
                            <dt class="text-ink-subtle">{{ __('Born in') }}</dt>
                            <dd class="text-ink">{{ $person->place_of_birth }}</dd>
                        </div>
                    @endif
                </dl>
            @endif

            @if ($person->biography)
                <div
                    x-data="{ open: false, clamped: false }"
                    x-init="$nextTick(() => { clamped = $refs.bio.scrollHeight > $refs.bio.clientHeight })"
                    class="flex flex-col gap-1"
                >
                    <p
                        x-ref="bio"
                        :class="open ? '' : 'line-clamp-5'"
                        class="text-sm leading-relaxed text-ink-muted"
                    >{{ $person->biography }}</p>
                    <button
                        type="button"
                        x-show="clamped || open"
                        x-on:click="open = ! open"
                        x-text="open ? '{{ __('Show less') }}' : '{{ __('Show more') }}'"
                        class="w-fit self-start text-xs text-ink-subtle hover:text-ink"
                    ></button>
                </div>
            @elseif ($this->deferredPending('details'))
                <div class="flex flex-col gap-1.5">
                    <div class="h-3 w-full animate-pulse rounded bg-surface-raised"></div>
                    <div class="h-3 w-full animate-pulse rounded bg-surface-raised"></div>
                    <div class="h-3 w-3/4 animate-pulse rounded bg-surface-raised"></div>
                </div>
            @endif
        </div>
    </div>

    {{-- Known For --}}
    @if ($this->knownFor->isNotEmpty())
        <x-media.poster-row :heading="__('Known for')">
            @foreach ($this->knownFor as $item)
                @php
                    $imageUrl = $item['poster_path']
                        ? config('services.tmdb.image_base_url').'/w342'.$item['poster_path']
                        : null;
                    $url = $this->filmographyUrl($item);
                    $inLibrary = $this->isInLibrary($item);
                @endphp

                <x-media.poster-card
                    :image="$imageUrl"
                    :name="$item['title'] ?? ''"
                    :subtitle="$item['release_date'] ? \Illuminate\Support\Carbon::parse($item['release_date'])->format('Y') : null"
                    :href="$url"
                    :type="($item['media_type'] ?? 'movie') === 'tv' ? 'show' : 'movie'"
                    wire:key="known-{{ $item['media_type'] }}-{{ $item['tmdb_id'] }}"
                >
                    @if ($inLibrary)
                        <x-slot:badge>
                            <x-media.badge tone="accent" variant="solid" icon="check-circle">
                                {{ __('In library') }}
                            </x-media.badge>
                        </x-slot:badge>
                    @endif
                </x-media.poster-card>
            @endforeach
        </x-media.poster-row>
    @elseif ($this->deferredPending('details'))
        <div class="flex flex-col gap-3">
            <div class="h-5 w-32 animate-pulse rounded bg-surface-raised"></div>
            <div class="flex gap-4">
                @foreach (range(1, 5) as $_)
                    <div class="h-48 w-32 animate-pulse rounded-lg bg-surface-raised"></div>
                @endforeach
            </div>
        </div>
    @endif

    {{-- Filmography --}}
    @if ($this->movies->isNotEmpty() || $this->tvShows->isNotEmpty())
        <div class="flex flex-col gap-8">
            <x-media.section-header :heading="__('Filmography')" />

            @if ($this->movies->isNotEmpty())
                <div class="flex flex-col gap-3">
                    <flux:heading>{{ __('Movies') }}</flux:heading>

                    <div class="flex flex-col divide-y divide-line">
                        @foreach ($this->movies as $item)
                            @php
                                $url = $this->filmographyUrl($item);
                                $year = filled($item['release_date'] ?? null) ? \Illuminate\Support\Carbon::parse($item['release_date'])->format('Y') : null;
                                $inLibrary = $this->isInLibrary($item);
                            @endphp

                            <div class="flex items-baseline gap-3 py-2.5" wire:key="movie-{{ $item['tmdb_id'] }}">
                                <span class="w-10 shrink-0 text-xs text-ink-subtle">{{ $year ?? '—' }}</span>
                                <a href="{{ $url }}" wire:navigate class="w-fit self-start text-sm font-medium text-ink hover:underline">
                                    {{ $item['title'] ?? '' }}
                                </a>
                                @if ($item['character'])
                                    <span class="text-xs text-ink-subtle">{{ __('as :character', ['character' => $item['character']]) }}</span>
                                @endif
                                @if ($inLibrary)
                                    <x-media.badge tone="accent" variant="outline" class="ml-auto shrink-0">
                                        {{ __('In library') }}
                                    </x-media.badge>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            @if ($this->tvShows->isNotEmpty())
                <div class="flex flex-col gap-3">
                    <flux:heading>{{ __('TV') }}</flux:heading>

                    <div class="flex flex-col divide-y divide-line">
                        @foreach ($this->tvShows as $item)
                            @php
                                $url = $this->filmographyUrl($item);
                                $year = filled($item['release_date'] ?? null) ? \Illuminate\Support\Carbon::parse($item['release_date'])->format('Y') : null;
                                $inLibrary = $this->isInLibrary($item);
                            @endphp

                            <div class="flex items-baseline gap-3 py-2.5" wire:key="tv-{{ $item['tmdb_id'] }}">
                                <span class="w-10 shrink-0 text-xs text-ink-subtle">{{ $year ?? '—' }}</span>
                                <a href="{{ $url }}" wire:navigate class="w-fit self-start text-sm font-medium text-ink hover:underline">
                                    {{ $item['title'] ?? '' }}
                                </a>
                                @if ($item['character'])
                                    <span class="text-xs text-ink-subtle">{{ __('as :character', ['character' => $item['character']]) }}</span>
                                @endif
                                @if ($inLibrary)
                                    <x-media.badge tone="accent" variant="outline" class="ml-auto shrink-0">
                                        {{ __('In library') }}
                                    </x-media.badge>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>
    @elseif ($this->deferredPending('details'))
        <div class="flex flex-col gap-3">
            <div class="h-5 w-32 animate-pulse rounded bg-surface-raised"></div>
            @foreach (range(1, 4) as $_)
                <div class="h-8 w-full animate-pulse rounded bg-surface-raised"></div>
            @endforeach
        </div>
    @endif

    @if ($this->deferredPending('details'))
        <div wire:poll.3s="pollDeferred('details')"></div>
    @endif
</x-page-container>
