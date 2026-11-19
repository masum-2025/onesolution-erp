<script setup>
import { ref } from 'vue';
import { RotateCcw, ScanLine, Search } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppField from '@/components/AppField.vue';
import EmptyState from '@/components/EmptyState.vue';
import { currentOrganization } from '@/lib/session';
import { formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { useFactorySetup } from '../setup';
import { variantLabel } from '../lib';
import RecutDialog from '../components/cutting/RecutDialog.vue';

/**
 * Bundle scan, for a phone or a barcode scanner (it types the code and
 * presses Enter): the bundle's order, variant, shade, plies, pieces and
 * pieces cut again; damaged pieces cut again from here. The last scans of
 * this visit stay listed below (kept in the page only).
 */
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const code = ref('');
const found = ref(null);
const error = ref('');
const busy = ref(false);
const recent = ref([]);
const input = ref(null);

async function look() {
    const text = code.value.trim();
    if (!text) return;
    busy.value = true;
    error.value = '';
    try {
        found.value = (await api.bundleByCode(text)).data;
        recent.value = [found.value, ...recent.value.filter((row) => row.id !== found.value.id)].slice(0, 10);
        code.value = '';
    } catch (failure) {
        found.value = null;
        error.value = failure.message;
    } finally {
        busy.value = false;
        input.value?.focus();
    }
}

const recutting = ref(false);
async function recutSaved() {
    recutting.value = false;
    code.value = found.value.code;
    await look();
}
</script>

<template>
    <PageFrame guide="factory_erp.guide.bundles" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }" :title="t('factory_erp.scan.title')" :description="t('factory_erp.scan.text')" width="md">
        <section class="card p-5">
            <form class="flex items-end gap-2" @submit.prevent="look">
                <AppField v-slot="{ id }" class="flex-1" :label="t('factory_erp.scan.code')" :error="error">
                    <input :id="id" ref="input" v-model="code" class="field-input font-mono" dir="ltr" autocomplete="off" autofocus maxlength="60" :placeholder="t('factory_erp.scan.code_hint')" />
                </AppField>
                <AppButton type="submit" variant="primary" :icon="Search" :loading="busy" :disabled="!code.trim()">{{ t('factory_erp.scan.find') }}</AppButton>
            </form>
        </section>

        <section v-if="found" class="card mt-5 p-5" aria-live="polite">
            <div class="flex flex-wrap items-center gap-2">
                <p class="min-w-0 flex-1 text-[16px] font-semibold text-fg">
                    {{ t('factory_erp.scan.bundle', { number: formatNumber(found.number) }) }}
                    <span class="ms-1 font-mono text-[12.5px] font-normal text-muted" dir="ltr">{{ found.code }}</span>
                </p>
                <AppBadge v-if="found.voided" tone="bad">{{ t('factory_erp.scan.voided') }}</AppBadge>
                <AppBadge v-if="found.recut" tone="warn">{{ t('factory_erp.bundles.recut', { pieces: formatNumber(found.recut) }) }}</AppBadge>
            </div>
            <dl class="mt-3 grid grid-cols-2 gap-x-4 gap-y-2 text-[13px] sm:grid-cols-3">
                <div><dt class="text-muted">{{ t('factory_erp.scan.order') }}</dt><dd><RouterLink class="font-medium text-brand hover:underline" :to="{ name: 'fac-order', params: { id: found.order_id }, query: { tab: 'cutting', cut: 'bundles' } }">{{ found.order_number }}</RouterLink></dd></div>
                <div><dt class="text-muted">{{ t('factory_erp.bundles.cols.variant') }}</dt><dd class="font-medium">{{ variantLabel(found.variant_key) || t('factory_erp.sheet.pieces') }}</dd></div>
                <div><dt class="text-muted">{{ t('factory_erp.bundles.cols.pieces') }}</dt><dd class="tabular font-medium">{{ formatNumber(found.quantity) }}</dd></div>
                <div><dt class="text-muted">{{ t('factory_erp.bundles.cols.shade') }}</dt><dd class="font-medium">{{ found.shade || '—' }}</dd></div>
                <div><dt class="text-muted">{{ t('factory_erp.bundles.cols.plies') }}</dt><dd class="tabular font-medium">{{ found.ply_from ? t('factory_erp.bundles.plies', { from: formatNumber(found.ply_from), to: formatNumber(found.ply_to) }) : '—' }}</dd></div>
            </dl>
            <AppButton v-if="setup.can('produce') && !found.voided" class="mt-4" variant="ghost" :icon="RotateCcw" @click="recutting = true">{{ t('factory_erp.recut.save') }}</AppButton>
        </section>

        <section class="card mt-5">
            <header class="border-b border-line px-5 py-3">
                <h2 class="text-[14px] font-semibold text-fg">{{ t('factory_erp.scan.recent') }}</h2>
            </header>
            <EmptyState v-if="!recent.length" compact :icon="ScanLine" :title="t('factory_erp.scan.empty_title')" :text="t('factory_erp.scan.empty_text')" />
            <ul v-else class="divide-y divide-line">
                <li v-for="row in recent" :key="row.id" class="flex items-center gap-3 px-5 py-2.5 text-[13px]">
                    <span class="font-mono text-[12px]" dir="ltr">{{ row.code }}</span>
                    <span class="min-w-0 flex-1 truncate text-muted">{{ row.order_number }} · {{ variantLabel(row.variant_key) || '—' }}</span>
                    <span class="tabular font-medium">{{ formatNumber(row.quantity) }}</span>
                </li>
            </ul>
        </section>

        <RecutDialog v-if="found" :open="recutting" :order-id="found.order_id" :bundle="found" @close="recutting = false" @saved="recutSaved" />
    </PageFrame>
</template>
