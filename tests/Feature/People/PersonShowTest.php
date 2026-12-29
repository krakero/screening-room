<?php

use App\Enums\TitleType;
use App\Jobs\RefreshPersonDetails;
use App\Models\Credit;
use App\Models\Person;
use App\Models\Title;
use App\Models\User;
use App\Services\Tmdb\TmdbClient;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config(['services.tmdb.token' => 'test-token']);
    config(['services.tmdb.base_url' => 'https://api.themoviedb.org/3']);
    config(['services.tmdb.image_base_url' => 'https://image.tmdb.org/t/p']);
    Http::preventStrayRequests();
});

function personFixture(): array
{
    return json_decode(
        file_get_contents(base_path('tests/Fixtures/tmdb/person_6384.json')),
        true,
    );
}

test('guests are redirected to the login page', function () {
    $person = Person::factory()->create();

    $this->get(route('people.show', $person))->assertRedirect(route('login'));
});

test('authenticated users can view a person page with stored data', function () {
    $this->actingAs(User::factory()->create());

    $person = Person::factory()->create([
        'name' => 'Keanu Reeves',
        'known_for_department' => 'Acting',
        'details_synced_at' => now(),
    ]);

    $this->get(route('people.show', $person))
        ->assertOk()
        ->assertSee('Keanu Reeves')
        ->assertSee('Acting');
});

test('it dispatches RefreshPersonDetails when details_synced_at is null', function () {
    Bus::fake();
    $this->actingAs(User::factory()->create());

    $person = Person::factory()->create(['details_synced_at' => null]);

    $this->get(route('people.show', $person))->assertOk();

    Bus::assertDispatched(RefreshPersonDetails::class, fn (RefreshPersonDetails $job) => $job->person->is($person));
});

test('it dispatches RefreshPersonDetails when details are stale (older than 7 days)', function () {
    Bus::fake();
    $this->actingAs(User::factory()->create());

    $person = Person::factory()->create(['details_synced_at' => now()->subDays(8)]);

    $this->get(route('people.show', $person))->assertOk();

    Bus::assertDispatched(RefreshPersonDetails::class);
});

test('it does not dispatch RefreshPersonDetails when details are fresh', function () {
    Bus::fake();
    $this->actingAs(User::factory()->create());

    $person = Person::factory()->create(['details_synced_at' => now()->subHours(1)]);

    $this->get(route('people.show', $person))->assertOk();

    Bus::assertNotDispatched(RefreshPersonDetails::class);
});

test('the job stores person details from TMDB fixture', function () {
    Http::fake([
        '*/person/6384*' => Http::response(personFixture()),
    ]);

    $person = Person::factory()->create(['tmdb_id' => 6384, 'details_synced_at' => null]);

    app(RefreshPersonDetails::class, ['person' => $person])->handle(
        app(TmdbClient::class)
    );

    $person->refresh();

    expect($person->name)->toBe('Keanu Reeves')
        ->and($person->biography)->toContain('Canadian actor')
        ->and($person->birthday->toDateString())->toBe('1964-09-02')
        ->and($person->deathday)->toBeNull()
        ->and($person->place_of_birth)->toBe('Beirut, Lebanon')
        ->and($person->details_synced_at)->not->toBeNull()
        ->and($person->filmography)->toBeArray()
        ->and(count($person->filmography))->toBe(3); // 2 movies + 1 deduped TV show
});

test('the job deduplicates TV entries, keeping highest episode_count', function () {
    Http::fake([
        '*/person/6384*' => Http::response(personFixture()),
    ]);

    $person = Person::factory()->create(['tmdb_id' => 6384]);

    app(RefreshPersonDetails::class, ['person' => $person])->handle(
        app(TmdbClient::class)
    );

    $person->refresh();

    $tvEntries = collect($person->filmography)->where('media_type', 'tv')->values();
    expect($tvEntries)->toHaveCount(1);
    expect($tvEntries->first()['episode_count'])->toBe(2);
});

test('filmography links to titles.show for library titles', function () {
    $this->actingAs(User::factory()->create());

    $title = Title::factory()->movie()->create(['tmdb_id' => 603]);

    $person = Person::factory()->create([
        'details_synced_at' => now(),
        'filmography' => [
            [
                'tmdb_id' => 603,
                'media_type' => 'movie',
                'title' => 'The Matrix',
                'character' => 'Neo',
                'release_date' => '1999-03-30',
                'poster_path' => null,
                'popularity' => 65.4,
                'vote_count' => 24000,
                'episode_count' => null,
            ],
        ],
    ]);

    $this->get(route('people.show', $person))
        ->assertOk()
        ->assertSee(route('titles.show', $title), false);
});

test('filmography links to titles.tmdb for titles not in library', function () {
    $this->actingAs(User::factory()->create());

    $person = Person::factory()->create([
        'details_synced_at' => now(),
        'filmography' => [
            [
                'tmdb_id' => 99999,
                'media_type' => 'movie',
                'title' => 'Unknown Film',
                'character' => null,
                'release_date' => '2020-01-01',
                'poster_path' => null,
                'popularity' => 1.0,
                'vote_count' => 10,
                'episode_count' => null,
            ],
        ],
    ]);

    $this->get(route('people.show', $person))
        ->assertOk()
        ->assertSee(route('titles.tmdb', ['type' => 'movie', 'tmdbId' => 99999]), false);
});

test('filmography uses type to avoid movie/TV tmdb_id collision', function () {
    $this->actingAs(User::factory()->create());

    // A TV show with tmdb_id 603 — same id as The Matrix (movie)
    $show = Title::factory()->create(['tmdb_id' => 603, 'type' => TitleType::Show]);

    $person = Person::factory()->create([
        'details_synced_at' => now(),
        'filmography' => [
            [
                'tmdb_id' => 603,
                'media_type' => 'movie',
                'title' => 'The Matrix',
                'character' => 'Neo',
                'release_date' => '1999-03-30',
                'poster_path' => null,
                'popularity' => 65.4,
                'vote_count' => 24000,
                'episode_count' => null,
            ],
            [
                'tmdb_id' => 603,
                'media_type' => 'tv',
                'title' => 'Some Show',
                'character' => 'Guest',
                'release_date' => '2010-01-01',
                'poster_path' => null,
                'popularity' => 5.0,
                'vote_count' => 100,
                'episode_count' => 1,
            ],
        ],
    ]);

    $response = $this->get(route('people.show', $person))->assertOk();

    // The TV entry (media_type=tv, tmdb_id=603) should link to titles.show for $show
    $response->assertSee(route('titles.show', $show), false);
    // The movie entry (media_type=movie, tmdb_id=603) has no movie in library, so it links to titles.tmdb
    $response->assertSee(route('titles.tmdb', ['type' => 'movie', 'tmdbId' => 603]), false);
});

test('title cast cards link to the person page', function () {
    Queue::fake();
    $this->actingAs(User::factory()->create());

    $person = Person::factory()->create(['name' => 'Keanu Reeves']);
    $title = Title::factory()->movie()->create();

    Credit::factory()->create([
        'person_id' => $person->id,
        'creditable_type' => (new Title)->getMorphClass(),
        'creditable_id' => $title->id,
        'character' => 'Neo',
        'order' => 0,
    ]);

    $this->get(route('titles.show', $title))
        ->assertOk()
        ->assertSee(route('people.show', $person), false);
});
