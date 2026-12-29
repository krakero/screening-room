<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Episode Refresh (days)
    |--------------------------------------------------------------------------
    |
    | A season's episodes are re-imported from TMDB if they were last synced
    | longer ago than this, in addition to whenever they've never been synced.
    |
    */

    'episode_refresh_days' => env('SHOWING_EPISODE_REFRESH_DAYS', 1),

];
