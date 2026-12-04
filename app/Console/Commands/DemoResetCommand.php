<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Public demo only (DEMO_MODE=true): wipe the database and uploaded files,
 * then seed the demo again. Scheduled nightly in routes/console.php.
 */
class DemoResetCommand extends Command
{
    protected $signature = 'demo:reset';

    protected $description = 'Wipe and re-seed a demo instance (only with DEMO_MODE=true)';

    public function handle(): int
    {
        if (! config('onse.demo') || ! config('onse.seed_demo_data')) {
            $this->error('Refusing: demo:reset wipes everything and runs only with DEMO_MODE=true and SEED_DEMO_DATA=true.');

            return self::FAILURE;
        }

        $this->call('migrate:fresh', ['--force' => true, '--seed' => true]);

        $disk = Storage::disk((string) config('filesystems.documents'));
        foreach ($disk->directories() as $directory) {
            $disk->deleteDirectory($directory);
        }
        foreach ($disk->files() as $file) {
            $disk->delete($file);
        }

        $this->info('Demo reset.');

        return self::SUCCESS;
    }
}
