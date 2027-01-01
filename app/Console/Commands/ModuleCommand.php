<?php

namespace App\Console\Commands;

use App\Modules\Module;
use App\Modules\Modules;
use Illuminate\Console\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A command that belongs to a module: while that is off it says so and does
 * nothing, whether the scheduler or a person runs it. Checked here rather
 * than in routes/console.php, so there is one answer for both.
 */
abstract class ModuleCommand extends Command
{
    abstract public function module(): Module;

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (! Modules::on($this->module())) {
            $this->line("The module \"{$this->module()->value}\" is turned off: nothing to do.");

            return self::SUCCESS;
        }

        return parent::execute($input, $output);
    }
}
