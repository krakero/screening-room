<?php

use App\Actions\Follows\SyncFollowState;
use App\Enums\FollowState;
use App\Models\Follow;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;

return new class extends Migration
{
    public function up(): void
    {
        Follow::query()
            ->where('state', FollowState::Abandoned)
            ->with('title')
            ->chunkById(200, function (Collection $follows): void {
                $sync = app(SyncFollowState::class);

                foreach ($follows as $follow) {
                    $follow->update([
                        'state' => FollowState::Watching,
                        'state_changed_at' => Carbon::now(),
                    ]);

                    $sync->handle($follow);
                }
            });
    }

    public function down(): void
    {
        // no-op: cannot know which follows were originally abandoned
    }
};
