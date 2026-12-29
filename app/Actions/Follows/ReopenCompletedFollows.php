<?php

namespace App\Actions\Follows;

use App\Enums\FollowState;
use App\Models\Follow;
use App\Models\Title;
use App\Support\DisplayTimezone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

final class ReopenCompletedFollows
{
    /**
     * How many follows to load at a time.
     */
    private const CHUNK_SIZE = 200;

    public function __construct(private readonly SyncFollowState $syncFollowState) {}

    /**
     * Moves Completed follows back to Watching when at least one episode has aired
     * since the follow was completed. SyncFollowState is authoritative; this method
     * provides the candidate prefilter and counts the follows that end up Watching.
     *
     * @param  Title|null  $title  When given, only that title's follows are considered.
     */
    public function handle(?Title $title = null): int
    {
        $count = 0;

        Follow::query()
            ->where('state', FollowState::Completed)
            ->when($title !== null, fn (Builder $query) => $query->where('title_id', $title->id))
            ->whereExists(function (QueryBuilder $query): void {
                // Aired-episode definition mirrors ShowProgress: season_number != 0,
                // non-null air_date, on or before today. The extra condition — air_date
                // on or after the completion date — catches shows that have new content.
                $query->select(DB::raw(1))
                    ->from('episodes')
                    ->whereColumn('episodes.title_id', 'follows.title_id')
                    ->where('season_number', '!=', 0)
                    ->whereNotNull('air_date')
                    ->where('air_date', '<=', DisplayTimezone::today())
                    ->whereRaw('episodes.air_date >= DATE(follows.state_changed_at)');
            })
            ->with('title')
            ->chunkById(self::CHUNK_SIZE, function (Collection $follows) use (&$count): void {
                foreach ($follows as $follow) {
                    $this->syncFollowState->handle($follow);

                    if ($follow->state === FollowState::Watching) {
                        $count++;
                    }
                }
            });

        return $count;
    }
}
