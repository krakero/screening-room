<?php

namespace App\Jobs;

use App\Models\Person;
use App\Services\Tmdb\TmdbClient;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RefreshPersonDetails implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly Person $person) {}

    public function uniqueId(): string
    {
        return (string) $this->person->id;
    }

    public function handle(TmdbClient $tmdb): void
    {
        $data = $tmdb->person($this->person->tmdb_id);

        $filmography = $this->extractFilmography($data['combined_credits'] ?? []);

        $this->person->update([
            'name' => $data['name'] ?? $this->person->name,
            'known_for_department' => $data['known_for_department'] ?? $this->person->known_for_department,
            'profile_path' => $data['profile_path'] ?? $this->person->profile_path,
            'biography' => filled($data['biography'] ?? null) ? $data['biography'] : null,
            'birthday' => filled($data['birthday'] ?? null) ? $data['birthday'] : null,
            'deathday' => filled($data['deathday'] ?? null) ? $data['deathday'] : null,
            'place_of_birth' => filled($data['place_of_birth'] ?? null) ? $data['place_of_birth'] : null,
            'filmography' => $filmography,
            'details_synced_at' => now(),
        ]);
    }

    /**
     * Trim combined_credits cast to what the person page needs, deduplicating TV entries.
     *
     * @param  array<string, mixed>  $combined
     * @return array<int, array<string, mixed>>
     */
    private function extractFilmography(array $combined): array
    {
        $entries = array_values(array_filter(
            is_array($combined['cast'] ?? null) ? $combined['cast'] : [],
            fn (mixed $c) => is_array($c),
        ));

        $seen = [];
        $filmography = [];

        foreach ($entries as $entry) {
            $mediaType = $entry['media_type'] ?? null;
            $tmdbId = $entry['id'] ?? null;

            if ($tmdbId === null || ! in_array($mediaType, ['movie', 'tv'], true)) {
                continue;
            }

            // Dedupe TV: keep one entry per show, preferring higher episode_count
            $key = "{$mediaType}:{$tmdbId}";
            if (isset($seen[$key])) {
                $existing = &$filmography[$seen[$key]];
                $existingCount = $existing['episode_count'] ?? 0;
                $thisCount = $entry['episode_count'] ?? 0;
                if ($thisCount > $existingCount) {
                    $existing['episode_count'] = $thisCount;
                    if (filled($entry['character'] ?? null) && ! filled($existing['character'] ?? null)) {
                        $existing['character'] = $entry['character'];
                    }
                }

                continue;
            }

            $seen[$key] = count($filmography);
            $filmography[] = [
                'tmdb_id' => $tmdbId,
                'media_type' => $mediaType,
                'title' => $entry['title'] ?? $entry['name'] ?? null,
                'character' => $entry['character'] ?? null,
                'release_date' => $entry['release_date'] ?? $entry['first_air_date'] ?? null,
                'poster_path' => $entry['poster_path'] ?? null,
                'popularity' => $entry['popularity'] ?? 0,
                'vote_count' => $entry['vote_count'] ?? 0,
                'episode_count' => $entry['episode_count'] ?? null,
            ];
        }

        return $filmography;
    }
}
