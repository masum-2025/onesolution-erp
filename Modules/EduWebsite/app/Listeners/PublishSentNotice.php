<?php

namespace Modules\EduWebsite\Listeners;

use App\Models\User;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Modules\EduWebsite\Services\Notices;
use Modules\EduWebsite\Services\Sites;
use Modules\Notices\Events\NoticeSent;
use Modules\Notices\Services\Board;

/**
 * A notice sent with "show on website" (Notices module) goes on the site's
 * notice board at once, in the sender's name (audited like one added here).
 * Nothing happens without a site or with the website module off.
 */
class PublishSentNotice
{
    public function __construct(private ModuleResolver $modules, private Sites $sites, private Notices $notices, private Board $board) {}

    public function handle(NoticeSent $event): void
    {
        $company = Organization::query()->find($event->companyId);
        if ($company === null || ! $this->modules->isEnabled('edu_website', $company)) {
            return;
        }
        $notice = $this->board->forWebsite($company, $event->noticeId);
        $site = $notice === null ? null : $this->sites->of($company);
        $actor = $notice === null || $notice['sent_by'] === null ? null : User::query()->find($notice['sent_by']);
        if ($site === null || $actor === null) {
            return;
        }
        $this->notices->save($company, $site, null, [
            'title' => $notice['title'], 'body' => $notice['body'], 'published_on' => $notice['sent_on'], 'pinned' => false, 'is_published' => true,
        ], $actor);
    }
}
