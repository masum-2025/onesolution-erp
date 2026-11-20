<?php

namespace Modules\FactoryErp\Dashboard;

use App\Platform\Attention\AttentionItem;
use App\Platform\Attention\Contracts\AttentionProvider;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Context\CurrentContext;
use Illuminate\Support\Facades\Gate;
use Modules\FactoryErp\Services\BackToBackLcs;
use Modules\FactoryErp\Services\CommercialAccess;
use Modules\FactoryErp\Services\ExportDocs;
use Modules\FactoryErp\Services\LcAmendments;
use Modules\FactoryErp\Services\LettersOfCredit;

/**
 * In the bell, for people who handle L/Cs: open letters of credit that
 * expire within the rule's days (factory_erp.lc_expiry_warn_days), accepted
 * BTB L/Cs that mature within factory_erp.btb_maturity_warn_days or are due;
 * for managers, L/C amendments waiting for their approval.
 */
final class LcWidgets implements AttentionProvider
{
    public function items(CurrentContext $context): array
    {
        $place = FactoryWidgets::place($context);
        if ($place === null) {
            return [];
        }
        $unit = $context->organization();
        $rules = app(RuleResolver::class);
        $ruleContext = app(RuleContextFactory::class)->forOrganization($unit);
        $commercial = app(CommercialAccess::class)->allows($unit);
        $items = [];

        if ($commercial || Gate::allows('factory_erp.merchandise', $unit)) {
            $days = (int) $rules->get('factory_erp.lc_expiry_warn_days', $ruleContext);
            $count = app(LettersOfCredit::class)->expiringCount($place[0], $place[1], $days);
            if ($count > 0) {
                $items[] = new AttentionItem('factory_erp.lc_expiring', __('factory_erp::dashboard.attention_lc_expiring'), $count, '/factory/lcs', 'warn');
            }
        }
        if ($commercial) {
            $days = (int) $rules->get('factory_erp.btb_maturity_warn_days', $ruleContext);
            $count = app(BackToBackLcs::class)->maturingCount($place[0], $place[1], $days);
            if ($count > 0) {
                $items[] = new AttentionItem('factory_erp.btb_maturing', __('factory_erp::dashboard.attention_btb_maturing'), $count, '/factory/btb-lcs?status=accepted', 'warn');
            }
            $days = (int) $rules->get('factory_erp.export_due_warn_days', $ruleContext);
            $count = app(ExportDocs::class)->dueCount($place[0], $place[1], $days);
            if ($count > 0) {
                $items[] = new AttentionItem('factory_erp.export_due', __('factory_erp::dashboard.attention_export_due'), $count, '/factory/export-docs?status=accepted', 'warn');
            }
        }
        if (Gate::allows('factory_erp.manage', $unit)) {
            $count = app(LcAmendments::class)->waitingCount($place[0], $place[1]);
            if ($count > 0) {
                $items[] = new AttentionItem('factory_erp.lc_amendments_waiting', __('factory_erp::dashboard.attention_lc_amendments'), $count, '/factory/btb-lcs?tab=amendments', 'info');
            }
        }

        return $items;
    }
}
