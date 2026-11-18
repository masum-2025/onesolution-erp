<script setup>
import { computed, ref } from 'vue';
import { useRoute } from 'vue-router';
import { ArrowLeft, ClipboardList, PenLine, SearchX } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatMoney, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { useFactorySetup } from '../setup';
import { fieldText } from '../lib';
import BomEditor from '../components/BomEditor.vue';
import OperationsEditor from '../components/OperationsEditor.vue';
import OrderDialog from '../components/OrderDialog.vue';
import StyleDialog from '../components/StyleDialog.vue';

/** One style: buyer, its attributes and values, its stages, own fields, its bill of materials and operation bulletin (edited here), and its orders. */
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const route = useRoute();
const view = useResource(() => api.style(route.params.id));
const style = computed(() => view.data.value?.data ?? null);
const buyer = computed(() => view.data.value?.meta?.buyer ?? null);
const names = computed(() => setup.attributeNames(style.value?.attribute_set_id));
const fields = computed(() => setup.fields('style').filter((field) => style.value?.extra?.[field.key] !== undefined));
const money = (minor) => formatMoney({ amount: minor, currency: setup.rules.value.order_currency });
const editing = ref(false);
const ordering = ref(false);
function bomSaved(data) {
    if (data === null) view.reload();
    else view.data.value = { ...view.data.value, data: { ...view.data.value.data, ...data } };
}
</script>

<template>
    <PageFrame guide="factory_erp.guide.style" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }" :title="style ? `${style.code} · ${style.name}` : ''" :description="style ? buyer?.name ?? '' : ''" :resource="view" :not-found="{ icon: SearchX, title: t('factory_erp.styles.not_found') }" :skeleton-rows="6" width="full">
        <template #before>
            <AppButton variant="ghost" size="sm" :to="{ name: 'fac-styles' }" :icon="ArrowLeft" class="mb-3">{{ t('factory_erp.styles.back') }}</AppButton>
        </template>
        <template v-if="setup.can('merchandise')" #actions>
            <AppButton :icon="PenLine" @click="editing = true">{{ t('factory_erp.styles.edit') }}</AppButton>
            <AppButton variant="primary" :icon="ClipboardList" @click="ordering = true">{{ t('factory_erp.orders.new') }}</AppButton>
        </template>
        <template v-if="style">

            <div class="card mb-5 grid grid-cols-1 gap-x-6 gap-y-3 p-5 text-[13.5px] sm:grid-cols-3">
                <div v-for="axis in style.variant_values" :key="axis.code">
                    <p class="text-muted">{{ names[axis.code] || axis.code }}</p>
                    <p class="flex flex-wrap gap-1"><AppBadge v-for="value in axis.values" :key="value" tone="outline">{{ value }}</AppBadge></p>
                </div>
                <div v-if="!style.variant_values.length"><p class="text-muted">{{ t('factory_erp.fields_.attribute_set') }}</p><p class="font-medium">{{ t('factory_erp.fields_.no_variants') }}</p></div>
                <div v-if="style.stage_template_id"><p class="text-muted">{{ t('factory_erp.fields_.stage_template') }}</p><p class="font-medium">{{ setup.stageTemplateName(style.stage_template_id) || '—' }}</p></div>
                <div><p class="text-muted">{{ t('factory_erp.styles.orders') }}</p><p class="tabular font-medium">{{ formatNumber(style.orders) }}</p></div>
                <div v-if="style.product_type"><p class="text-muted">{{ t('factory_erp.fields_.product_type') }}</p><p class="font-medium">{{ style.product_type }}</p></div>
                <div v-for="field in fields" :key="field.key"><p class="text-muted">{{ field.label }}</p><p class="font-medium">{{ fieldText(field, style.extra[field.key], money) }}</p></div>
                <div v-if="style.note" class="sm:col-span-3"><p class="text-muted">{{ t('factory_erp.fields_.note') }}</p><p class="whitespace-pre-line">{{ style.note }}</p></div>
            </div>

            <BomEditor :style-record="style" :editable="setup.can('merchandise')" @saved="bomSaved" />
            <OperationsEditor class="mt-5" :style-record="style" :editable="setup.can('merchandise')" @saved="bomSaved" />

            <StyleDialog :open="editing" :style="style" @close="editing = false" @saved="editing = false; view.reload()" @conflict="editing = false; view.reload()" />
            <OrderDialog :open="ordering" :style-id="style.id" @close="ordering = false" />
        </template>
    </PageFrame>
</template>
