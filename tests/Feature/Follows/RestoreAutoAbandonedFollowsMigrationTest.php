<?php

use App\Enums\FollowState;
use App\Models\Episode;
use App\Models\Follow;
use App\Models\Play;
use App\Models\Season;
use App\Models\Title;

function restoreMigration(): object
{
    return require database_path('migrations/2026_12_29_000000_restore_auto_abandoned_follows.php');
}

test('restores an abandoned follow to watching when the show has unwatched episodes', function () {
    $title = Title::factory()->show()->create(['in_production' => true]);
    $season = Season::factory()->for($title)->create(['season_number' => 1]);
    Episode::factory()->for($season)->create([
        'title_id' => $title->id,
        'season_number' => 1,
        'episode_number' => 1,
        'air_date' => now()->subDays(7)->toDateString(),
    ]);

    $follow = Follow::factory()->for($title)->abandoned()->create();

    restoreMigration()->up();

    expect($follow->fresh()->state)->toBe(FollowState::Watching);
});

test('restores an abandoned follow to completed when the show has ended and all episodes are watched', function () {
    $title = Title::factory()->show()->create(['in_production' => false]);
    $season = Season::factory()->for($title)->create(['season_number' => 1]);
    $episode = Episode::factory()->for($season)->create([
        'title_id' => $title->id,
        'season_number' => 1,
        'episode_number' => 1,
        'air_date' => now()->subDays(7)->toDateString(),
    ]);
    Play::withoutEvents(fn () => Play::factory()->for($episode, 'playable')->create());

    $follow = Follow::factory()->for($title)->abandoned()->create();

    restoreMigration()->up();

    expect($follow->fresh()->state)->toBe(FollowState::Completed);
});

test('restores an abandoned follow to watching when the show is in production and caught up', function () {
    $title = Title::factory()->show()->create(['in_production' => true]);
    $season = Season::factory()->for($title)->create(['season_number' => 1]);
    $episode = Episode::factory()->for($season)->create([
        'title_id' => $title->id,
        'season_number' => 1,
        'episode_number' => 1,
        'air_date' => now()->subDays(7)->toDateString(),
    ]);
    Play::withoutEvents(fn () => Play::factory()->for($episode, 'playable')->create());

    $follow = Follow::factory()->for($title)->abandoned()->create();

    restoreMigration()->up();

    expect($follow->fresh()->state)->toBe(FollowState::Watching);
});

test('leaves non-abandoned follows untouched', function (FollowState $state) {
    $title = Title::factory()->show()->create(['in_production' => true]);
    $follow = Follow::factory()->for($title)->create(['state' => $state]);

    restoreMigration()->up();

    expect($follow->fresh()->state)->toBe($state);
})->with([FollowState::Watching, FollowState::Paused, FollowState::Completed]);

test('down is a no-op', function () {
    $title = Title::factory()->show()->create();
    $follow = Follow::factory()->for($title)->abandoned()->create();

    restoreMigration()->down();

    expect($follow->fresh()->state)->toBe(FollowState::Abandoned);
});
