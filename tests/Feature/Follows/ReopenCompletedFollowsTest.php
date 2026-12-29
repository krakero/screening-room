<?php

use App\Actions\Follows\ReopenCompletedFollows;
use App\Enums\FollowState;
use App\Models\Episode;
use App\Models\Follow;
use App\Models\Play;
use App\Models\Season;
use App\Models\Title;
use Illuminate\Console\Scheduling\Schedule;

test('reopens a completed follow when a new episode has aired since completion', function () {
    $title = Title::factory()->show()->create(['in_production' => true]);
    $season = Season::factory()->for($title)->create(['season_number' => 1]);
    Episode::factory()->for($season)->create([
        'title_id' => $title->id,
        'season_number' => 1,
        'episode_number' => 1,
        'air_date' => now()->subDays(7)->toDateString(),
    ]);

    $follow = Follow::factory()->for($title)->completed()->create([
        'state_changed_at' => now()->subDays(30),
    ]);

    $count = app(ReopenCompletedFollows::class)->handle();

    expect($count)->toBe(1)
        ->and($follow->fresh()->state)->toBe(FollowState::Watching);
});

test('does not reopen when the new episode has not aired yet', function () {
    $title = Title::factory()->show()->create(['in_production' => true]);
    $season = Season::factory()->for($title)->create(['season_number' => 1]);
    Episode::factory()->for($season)->unaired()->create([
        'title_id' => $title->id,
        'season_number' => 1,
        'episode_number' => 1,
    ]);

    $follow = Follow::factory()->for($title)->completed()->create([
        'state_changed_at' => now()->subDays(30),
    ]);

    $count = app(ReopenCompletedFollows::class)->handle();

    expect($count)->toBe(0)
        ->and($follow->fresh()->state)->toBe(FollowState::Completed);
});

test('does not reopen when all aired episodes since completion are watched', function () {
    $title = Title::factory()->show()->create(['in_production' => false]);
    $season = Season::factory()->for($title)->create(['season_number' => 1]);
    $episode = Episode::factory()->for($season)->create([
        'title_id' => $title->id,
        'season_number' => 1,
        'episode_number' => 1,
        'air_date' => now()->subDays(7)->toDateString(),
    ]);
    Play::withoutEvents(fn () => Play::factory()->for($episode, 'playable')->create());

    $follow = Follow::factory()->for($title)->completed()->create([
        'state_changed_at' => now()->subDays(30),
    ]);

    $count = app(ReopenCompletedFollows::class)->handle();

    expect($count)->toBe(0)
        ->and($follow->fresh()->state)->toBe(FollowState::Completed);
});

test('leaves paused and abandoned follows untouched', function (FollowState $state) {
    $title = Title::factory()->show()->create(['in_production' => true]);
    $season = Season::factory()->for($title)->create(['season_number' => 1]);
    Episode::factory()->for($season)->create([
        'title_id' => $title->id,
        'season_number' => 1,
        'episode_number' => 1,
        'air_date' => now()->subDays(7)->toDateString(),
    ]);

    $follow = Follow::factory()->for($title)->create([
        'state' => $state,
        'state_changed_at' => now()->subDays(30),
    ]);

    $count = app(ReopenCompletedFollows::class)->handle();

    expect($count)->toBe(0)
        ->and($follow->fresh()->state)->toBe($state);
})->with([FollowState::Paused, FollowState::Abandoned]);

test('title-scoped call only reopens follows for the given title', function () {
    $completedAt = now()->subDays(30);

    $titleA = Title::factory()->show()->create(['in_production' => true]);
    $seasonA = Season::factory()->for($titleA)->create(['season_number' => 1]);
    Episode::factory()->for($seasonA)->create([
        'title_id' => $titleA->id,
        'season_number' => 1,
        'episode_number' => 1,
        'air_date' => now()->subDays(7)->toDateString(),
    ]);
    $followA = Follow::factory()->for($titleA)->completed()->create(['state_changed_at' => $completedAt]);

    $titleB = Title::factory()->show()->create(['in_production' => true]);
    $seasonB = Season::factory()->for($titleB)->create(['season_number' => 1]);
    Episode::factory()->for($seasonB)->create([
        'title_id' => $titleB->id,
        'season_number' => 1,
        'episode_number' => 2,
        'air_date' => now()->subDays(7)->toDateString(),
    ]);
    $followB = Follow::factory()->for($titleB)->completed()->create(['state_changed_at' => $completedAt]);

    app(ReopenCompletedFollows::class)->handle($titleA);

    expect($followA->fresh()->state)->toBe(FollowState::Watching)
        ->and($followB->fresh()->state)->toBe(FollowState::Completed);
});

test('returns the count of follows moved to watching', function () {
    $completedAt = now()->subDays(30);

    // Two follows that should be reopened (in_production, episodes unwatched)
    foreach (range(1, 2) as $i) {
        $title = Title::factory()->show()->create(['in_production' => true]);
        $season = Season::factory()->for($title)->create(['season_number' => 1]);
        Episode::factory()->for($season)->create([
            'title_id' => $title->id,
            'season_number' => 1,
            'episode_number' => $i,
            'air_date' => now()->subDays(7)->toDateString(),
        ]);
        Follow::factory()->for($title)->completed()->create(['state_changed_at' => $completedAt]);
    }

    // One follow that should stay completed (show ended, all episodes watched)
    $ended = Title::factory()->show()->create(['in_production' => false]);
    $endedSeason = Season::factory()->for($ended)->create(['season_number' => 1]);
    $endedEp = Episode::factory()->for($endedSeason)->create([
        'title_id' => $ended->id,
        'season_number' => 1,
        'episode_number' => 3,
        'air_date' => now()->subDays(7)->toDateString(),
    ]);
    Play::withoutEvents(fn () => Play::factory()->for($endedEp, 'playable')->create());
    Follow::factory()->for($ended)->completed()->create(['state_changed_at' => $completedAt]);

    $count = app(ReopenCompletedFollows::class)->handle();

    expect($count)->toBe(2);
});

test('the follows:reopen-completed command runs and reports the count', function () {
    $title = Title::factory()->show()->create(['in_production' => true]);
    $season = Season::factory()->for($title)->create(['season_number' => 1]);
    Episode::factory()->for($season)->create([
        'title_id' => $title->id,
        'season_number' => 1,
        'episode_number' => 1,
        'air_date' => now()->subDays(7)->toDateString(),
    ]);
    Follow::factory()->for($title)->completed()->create([
        'state_changed_at' => now()->subDays(30),
    ]);

    $this->artisan('follows:reopen-completed')
        ->expectsOutputToContain('1')
        ->assertSuccessful();
});

test('the command is registered in the schedule at 05:15 daily without overlapping', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_contains($event->command, 'follows:reopen-completed'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('15 5 * * *');
});
