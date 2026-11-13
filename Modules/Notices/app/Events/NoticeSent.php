<?php

namespace Modules\Notices\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A notice went out (EduWebsite shows "show on website" ones). Ids only;
 * read it through Modules\Notices\Services\Board::forWebsite().
 */
class NoticeSent
{
    use Dispatchable;

    public function __construct(public string $companyId, public string $noticeId) {}
}
