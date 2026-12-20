<?php

declare(strict_types=1);

namespace App\Console\Commands\Activity;

use App\Service\Activity\ActivityService;
use Illuminate\Console\Command;

class ActivityPruneCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'activity:prune';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Deletes tracked activity that is older than the retention period of its user.';

    /**
     * Execute the console command.
     */
    public function handle(ActivityService $activityService): int
    {
        $deleted = $activityService->prune();
        $this->info('Deleted '.$deleted.' activities.');

        return self::SUCCESS;
    }
}
