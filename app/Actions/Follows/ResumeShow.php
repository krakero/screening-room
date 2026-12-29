<?php

namespace App\Actions\Follows;

use App\Enums\FollowState;
use App\Models\Follow;
use Illuminate\Support\Carbon;

class ResumeShow
{
    public function __construct(private SyncFollowState $syncFollowState) {}

    public function handle(Follow $follow): Follow
    {
        $follow->update([
            'state' => FollowState::Watching,
            'state_changed_at' => Carbon::now(),
        ]);

        return $this->syncFollowState->handle($follow);
    }
}
