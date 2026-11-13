<?php

namespace Modules\Notices\Jobs;

use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Notices\Services\Notices;

/**
 * Sends one notice to everyone in its audience, off the request (a whole
 * school is thousands of people). Nothing goes while the module is off at
 * the company; the notice waits in "sending" and goes once it is on again.
 */
class SendNotice implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public string $companyId, public string $noticeId) {}

    public function handle(Notices $notices, ModuleResolver $modules): void
    {
        $company = Organization::query()->find($this->companyId);
        if ($company === null || ! $modules->isEnabled('notices', $company)) {
            return;
        }
        $notices->deliver($company, $this->noticeId);
    }
}
