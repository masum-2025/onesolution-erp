<?php

namespace Modules\Attendance\Console;

use Illuminate\Console\Command;
use Modules\Attendance\Services\TimerAlerts as Alerts;

/** Every morning: reviewers hear about timers that stopped by themselves and still wait. */
class TimerAlerts extends Command
{
    protected $signature = 'attendance:timer-alerts';

    protected $description = 'Tell reviewers about attendance timers that stopped by themselves.';

    public function handle(Alerts $alerts): int
    {
        $this->info('Told reviewers of '.$alerts->run().' unit(s).');

        return self::SUCCESS;
    }
}
