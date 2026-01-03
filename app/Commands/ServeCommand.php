<?php

namespace App\Commands;

use Illuminate\Console\Command;

class ServeCommand extends Command
{
    protected $signature = 'serve';

    protected $description = 'Command description';

    public function handle()
    {
        $this->info("Serve command executed successfully.");
    }
}
