<?php

namespace App\Console\Commands;

use App\Relay\RelayControl;
use Illuminate\Console\Command;

class RestartRelay extends Command
{
    protected $signature = 'console:relay-restart';

    protected $description = 'End the running relay, so that its process manager starts it again with the current code';

    public function handle(RelayControl $control): int
    {
        $control->restart();
        $this->info('The relay has been told to restart.');

        return self::SUCCESS;
    }
}
