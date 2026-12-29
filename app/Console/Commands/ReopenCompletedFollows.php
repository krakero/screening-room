<?php

namespace App\Console\Commands;

use App\Actions\Follows\ReopenCompletedFollows as ReopenCompletedFollowsAction;
use Illuminate\Console\Command;

class ReopenCompletedFollows extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'follows:reopen-completed';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Reopen completed follows when new episodes have aired since completion';

    public function __construct(private readonly ReopenCompletedFollowsAction $reopenCompletedFollows)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $count = $this->reopenCompletedFollows->handle();

        $this->info("Reopened {$count} completed follow(s).");

        return self::SUCCESS;
    }
}
