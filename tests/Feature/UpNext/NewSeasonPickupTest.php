<?php

use App\Actions\Follows\PauseShow;
use App\Actions\Follows\ReopenCompletedFollows;
use App\Actions\Follows\ResumeShow;
use App\Enums\FollowState;
use App\Enums\PlaySource;
use App\Models\Episode;
use App\Models\Follow;
use App\Models\Play;
use App\Models\Season;
use App\Models\Title;
use App\Services\UpNext\ContinueWatchingQuery;

// (a) A caught-up Watching show isn't on Continue Watching; a new season's E1 airs; the
// show appears, and it stays Watching through a long gap since last play (current-season
// rule, so the 30-day staleness filter doesn't apply).
test('a caught-up show reappears when a new season premieres regardless of play gap', function () {
    $title = Title::factory()->show()->create();
    $season1 = Season::factory()->for($title)->create(['season_number' => 1]);
    $ep1s1 = Episode::factory()->aired()->for($season1)->create(['title_id' => $title->id, 'season_number' => 1, 'episode_number' => 1]);

    Play::withoutEvents(fn () => $ep1s1->plays()->create(['watched_at' => now()->subDays(60), 'source' => PlaySource::Manual]));
    Follow::factory()->for($title)->create(['last_played_at' => now()->subDays(60)]);

    // No unwatched episode → not on Continue Watching.
    expect(app(ContinueWatchingQuery::class)->get()->pluck('title.id'))->not->toContain($title->id);

    $season2 = Season::factory()->for($title)->create(['season_number' => 2]);
    Episode::factory()->aired()->for($season2)->create(['title_id' => $title->id, 'season_number' => 2, 'episode_number' => 1]);

    // S2E1 is in the current season, so the 30-day staleness gate is bypassed.
    expect(app(ContinueWatchingQuery::class)->get()->pluck('title.id'))->toContain($title->id);
});

// (b) A Completed follow is reopened via ReopenCompletedFollows when new episodes land
// and the show then appears on Continue Watching.
test('a completed follow is reopened by ReopenCompletedFollows and the show reappears', function () {
    $title = Title::factory()->show()->create(['in_production' => false]);
    $season1 = Season::factory()->for($title)->create(['season_number' => 1]);
    $ep1s1 = Episode::factory()->aired()->for($season1)->create(['title_id' => $title->id, 'season_number' => 1, 'episode_number' => 1]);

    Play::withoutEvents(fn () => $ep1s1->plays()->create(['watched_at' => now()->subDays(10), 'source' => PlaySource::Manual]));
    $follow = Follow::factory()->completed()->for($title)->create(['state_changed_at' => now()->subDays(5)]);

    // Completed state → not on Continue Watching.
    expect(app(ContinueWatchingQuery::class)->get()->pluck('title.id'))->not->toContain($title->id);

    $season2 = Season::factory()->for($title)->create(['season_number' => 2]);
    Episode::factory()->aired()->for($season2)->create([
        'title_id' => $title->id,
        'season_number' => 2,
        'episode_number' => 1,
        'air_date' => today(),
    ]);

    app(ReopenCompletedFollows::class)->handle($title);

    expect($follow->fresh()->state)->toBe(FollowState::Watching);
    expect(app(ContinueWatchingQuery::class)->get()->pluck('title.id'))->toContain($title->id);
});

// (c) A manually Abandoned show with a new season doesn't appear; after ResumeShow it does.
test('an abandoned show does not appear; after resuming it does', function () {
    $title = Title::factory()->show()->create();
    $season1 = Season::factory()->for($title)->create(['season_number' => 1]);
    $ep1s1 = Episode::factory()->aired()->for($season1)->create(['title_id' => $title->id, 'season_number' => 1, 'episode_number' => 1]);

    Play::withoutEvents(fn () => $ep1s1->plays()->create(['watched_at' => now()->subDays(60), 'source' => PlaySource::Manual]));
    $follow = Follow::factory()->abandoned()->for($title)->create();

    $season2 = Season::factory()->for($title)->create(['season_number' => 2]);
    Episode::factory()->aired()->for($season2)->create(['title_id' => $title->id, 'season_number' => 2, 'episode_number' => 1]);

    // Abandoned → not on Continue Watching.
    expect(app(ContinueWatchingQuery::class)->get()->pluck('title.id'))->not->toContain($title->id);

    app(ResumeShow::class)->handle($follow);

    expect($follow->fresh()->state)->toBe(FollowState::Watching);
    expect(app(ContinueWatchingQuery::class)->get()->pluck('title.id'))->toContain($title->id);
});

// (d) A Paused show behaves like (c).
test('a paused show does not appear; after resuming it does', function () {
    $title = Title::factory()->show()->create();
    $season1 = Season::factory()->for($title)->create(['season_number' => 1]);
    $ep1s1 = Episode::factory()->aired()->for($season1)->create(['title_id' => $title->id, 'season_number' => 1, 'episode_number' => 1]);

    Play::withoutEvents(fn () => $ep1s1->plays()->create(['watched_at' => now()->subDays(60), 'source' => PlaySource::Manual]));
    $follow = Follow::factory()->paused()->for($title)->create();

    $season2 = Season::factory()->for($title)->create(['season_number' => 2]);
    Episode::factory()->aired()->for($season2)->create(['title_id' => $title->id, 'season_number' => 2, 'episode_number' => 1]);

    // Paused → not on Continue Watching.
    expect(app(ContinueWatchingQuery::class)->get()->pluck('title.id'))->not->toContain($title->id);

    app(ResumeShow::class)->handle($follow);

    expect($follow->fresh()->state)->toBe(FollowState::Watching);
    expect(app(ContinueWatchingQuery::class)->get()->pluck('title.id'))->toContain($title->id);
});

// (e) Watching an episode of an abandoned show (with events on, so PlayObserver runs) flips
// it to Watching and the show appears on Continue Watching.
test('watching an episode of an abandoned show un-abandons it and it appears on continue watching', function () {
    $title = Title::factory()->show()->create();
    $season1 = Season::factory()->for($title)->create(['season_number' => 1]);
    $ep1s1 = Episode::factory()->aired()->for($season1)->create(['title_id' => $title->id, 'season_number' => 1, 'episode_number' => 1]);

    Play::withoutEvents(fn () => $ep1s1->plays()->create(['watched_at' => now()->subDays(60), 'source' => PlaySource::Manual]));
    $follow = Follow::factory()->abandoned()->for($title)->create();

    $season2 = Season::factory()->for($title)->create(['season_number' => 2]);
    $ep1s2 = Episode::factory()->aired()->for($season2)->create(['title_id' => $title->id, 'season_number' => 2, 'episode_number' => 1]);
    Episode::factory()->aired()->for($season2)->create(['title_id' => $title->id, 'season_number' => 2, 'episode_number' => 2]);

    // Abandoned → not on Continue Watching.
    expect(app(ContinueWatchingQuery::class)->get()->pluck('title.id'))->not->toContain($title->id);

    // Watch S2E1 with events: PlayObserver flips Abandoned → Watching, then SyncFollowState.
    Play::factory()->for($ep1s2, 'playable')->create(['watched_at' => now()]);

    $follow->refresh();
    expect($follow->state)->toBe(FollowState::Watching);
    expect(app(ContinueWatchingQuery::class)->get()->pluck('title.id'))->toContain($title->id);
});
