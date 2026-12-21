<?php

namespace App\Console\Commands;

use App\Sdrtrunk\Simulator;
use Illuminate\Console\Command;
use React\EventLoop\Loop;

class RunSimulator extends Command
{
    protected $signature = 'console:simulate {--port=8091 : Port to listen on, on this machine only}';

    protected $description = 'Run a stand-in for sdrtrunk that plays recorded calls, for development without a radio';

    public function handle(): int
    {
        $simulator = new Simulator(Loop::get(), '127.0.0.1:'.$this->option('port'), fn (string $line) => $this->line($line));

        $this->info('Simulated sdrtrunk running at '.$simulator->url().' with API token "'.Simulator::TOKEN.'". Press Ctrl+C to stop.');
        Loop::run();

        return self::SUCCESS;
    }
}
