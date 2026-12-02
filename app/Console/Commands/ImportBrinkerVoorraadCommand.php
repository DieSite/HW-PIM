<?php

namespace App\Console\Commands;

use App\Jobs\ImportVoorraadBrinkerJob;
use Illuminate\Console\Command;

class ImportBrinkerVoorraadCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'import:brinker-voorraad {--now : Run the sync in this process instead of queueing it}';

    /**
     * @var string
     */
    protected $description = 'Sync voorraad_brinker from the Brinker API';

    public function handle(): int
    {
        if ($this->option('now')) {
            ImportVoorraadBrinkerJob::dispatchSync();
            $this->info('Brinker voorraad synced; see the log for the summary.');

            return self::SUCCESS;
        }

        ImportVoorraadBrinkerJob::dispatch();
        $this->info('Brinker voorraad sync queued.');

        return self::SUCCESS;
    }
}
