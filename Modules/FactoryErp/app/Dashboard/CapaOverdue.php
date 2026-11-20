<?php

namespace Modules\FactoryErp\Dashboard;

use App\Platform\Attention\AttentionItem;
use App\Platform\Attention\Contracts\AttentionProvider;
use App\Platform\Tenancy\Context\CurrentContext;
use Illuminate\Support\Facades\Gate;
use Modules\FactoryErp\Services\Capas;

/**
 * In the bell for QC: corrective actions still open after their due day.
 */
final class CapaOverdue implements AttentionProvider
{
    public function items(CurrentContext $context): array
    {
        $place = FactoryWidgets::place($context);
        if ($place === null || ! Gate::allows('factory_erp.qc', $context->organization())) {
            return [];
        }
        $count = app(Capas::class)->overdueCount(...$place);

        return $count === 0 ? [] : [new AttentionItem('factory_erp.capa_overdue', __('factory_erp::dashboard.attention_capa'), $count, '/factory/capas?status=overdue', 'bad')];
    }
}
