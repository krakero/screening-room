<?php

namespace App\Actions\Follows;

use App\Enums\FollowState;
use App\Models\Follow;
use Illuminate\Support\Carbon;

class AbandonShow
{
    public function handle(Follow $follow): Follow
    {
        $follow->update([
            'state' => FollowState::Abandoned,
            'state_changed_at' => Carbon::now(),
        ]);

        return $follow;
    }
}
