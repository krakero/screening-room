<?php

namespace App\Models;

use Database\Factories\PersonFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tmdb_id
 * @property string $name
 * @property string|null $known_for_department
 * @property string|null $profile_path
 * @property string|null $biography
 * @property Carbon|null $birthday
 * @property Carbon|null $deathday
 * @property string|null $place_of_birth
 * @property array<int, array<string, mixed>>|null $filmography
 * @property Carbon|null $details_synced_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['tmdb_id', 'name', 'known_for_department', 'profile_path', 'biography', 'birthday', 'deathday', 'place_of_birth', 'filmography', 'details_synced_at'])]
class Person extends Model
{
    /** @use HasFactory<PersonFactory> */
    use HasFactory;

    /**
     * @return HasMany<Credit, $this>
     */
    public function credits(): HasMany
    {
        return $this->hasMany(Credit::class);
    }

    public function profileUrl(string $size = 'w185'): ?string
    {
        if ($this->profile_path === null) {
            return null;
        }

        return config('services.tmdb.image_base_url')."/{$size}{$this->profile_path}";
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'birthday' => 'date',
            'deathday' => 'date',
            'filmography' => 'array',
            'details_synced_at' => 'datetime',
        ];
    }
}
