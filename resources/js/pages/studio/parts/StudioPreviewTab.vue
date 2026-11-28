<script setup>
import { computed, ref, watch } from 'vue';
import { Monitor, Paperclip, Plus, Search, Smartphone } from 'lucide-vue-next';
import { AppSegmented } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import { direction, i18n, loadNamespaces, t, tIn } from '@/lib/i18n';
import { localeTag, minorToDecimalString } from '@/lib/format';
import { labelOf, previewOf, sampleRows } from '@/lib/studio';

/**
 * The live preview (VB-3c): the list and the form one kind of record would
 * get from the generated screens, drawn from the blueprint as it is now
 * (saved or not) with sample records, on a computer or a phone, in Bangla
 * or English. Nothing is sent anywhere; the buttons do nothing.
 */
const props = defineProps({ blueprint: { type: Object, required: true }, entity: { type: String, required: true } });

const lang = ref(i18n.locale === 'bn' ? 'bn' : 'en');
const screen = ref('desktop');
const ready = ref(true);
watch(lang, async (value) => {
    ready.value = false;
    await loadNamespaces(['studio'], value);
    ready.value = true;
}, { immediate: true });

const tx = (key, params) => (ready.value ? tIn(lang.value, `studio.preview.${key}`, params) : '');
const view = computed(() => previewOf(props.blueprint, props.entity));
const digits = computed(() => new Intl.NumberFormat(localeTag(lang.value)));
const number = (value) => digits.value.format(value);
const rows = computed(() => sampleRows(props.blueprint, props.entity, lang.value, 5, number));
const fieldOf = (name) => view.value.fields.find((field) => field.name === name);
const columns = computed(() => view.value.columns.map(fieldOf).filter(Boolean));
const label = (value, fallback = '') => labelOf(value, lang.value) || fallback;
const stateLabel = (key) => label(view.value.states.find((state) => state.key === key)?.label, key);
const tone = (key) => (view.value.locked.includes(key) ? 'ok' : view.value.states[0]?.key === key ? 'neutral' : 'brand');
const firstSteps = computed(() => view.value.steps.filter((step) => step.from.includes(view.value.states[0]?.key)));

/** A sample value as the generated list shows it (no currency: each company's own is used). */
function shown(field, value) {
    if (value === null || value === undefined || value === '') return '—';
    switch (field.type) {
        case 'money':
            return new Intl.NumberFormat(localeTag(lang.value), { minimumFractionDigits: 2 }).format(minorToDecimalString(value, 2));
        case 'integer':
        case 'quantity':
            return number(Number(value));
        case 'date':
            return new Intl.DateTimeFormat(localeTag(lang.value), { dateStyle: 'medium', timeZone: 'UTC' }).format(new Date(`${value}T00:00:00Z`));
        case 'boolean':
            return tx(value ? 'yes' : 'no');
        case 'enum':
            return label(field.options?.[value], value);
        case 'employee':
            return tx('employee', { n: number(value.employee) });
        default:
            return String(value);
    }
}

const sample = computed(() => rows.value[0] ?? {});
const inputType = (field) => ({ integer: 'number', quantity: 'number', date: 'date' })[field.type] ?? 'text';
</script>

<template>
    <section class="grid gap-4">
        <div class="flex flex-wrap items-center gap-3">
            <AppSegmented v-model="screen" size="sm" :label="t('studio.preview.screen')"
                          :options="[{ value: 'desktop', label: t('studio.preview.desktop'), icon: Monitor }, { value: 'mobile', label: t('studio.preview.mobile'), icon: Smartphone }]" />
            <AppSegmented v-model="lang" size="sm" :label="t('studio.preview.language')"
                          :options="[{ value: 'bn', label: t('studio.words.bangla') }, { value: 'en', label: t('studio.words.english') }]" />
            <p class="text-[12.5px] text-muted">{{ t('studio.preview.note') }}</p>
        </div>

        <p v-if="!view || !view.fields.length" class="card p-5 text-[13.5px] text-muted">{{ t('studio.preview.no_fields') }}</p>

        <div v-else :dir="direction(lang)" :lang="lang" class="mx-auto grid w-full gap-4 rounded-2xl border border-line bg-subtle p-3 sm:p-4"
             :class="screen === 'mobile' ? 'max-w-[390px]' : ''" data-preview>
            <!-- The list -->
            <div class="card grid gap-3 p-4">
                <div class="flex flex-wrap items-center gap-2">
                    <h3 class="text-[16px] font-semibold">{{ label(view.plural, entity) }}</h3>
                    <span class="ms-auto inline-flex items-center gap-1.5 rounded-lg bg-brand px-3 py-1.5 text-[12.5px] font-medium text-white">
                        <Plus class="size-3.5" aria-hidden="true" />{{ tx('add', { what: label(view.label, entity) }) }}
                    </span>
                </div>
                <div class="flex flex-wrap gap-2">
                    <span v-if="view.search.length" class="field-input flex min-w-40 flex-1 items-center gap-2 text-muted">
                        <Search class="size-3.5" aria-hidden="true" />{{ tx('search', { fields: view.search.map((name) => label(fieldOf(name)?.label, name)).join(', ') }) }}
                    </span>
                    <span v-if="view.states.length" class="field-input w-auto text-[12.5px]">{{ tx('status') }}: {{ tx('all') }}</span>
                    <span v-for="name in view.filters" :key="name" class="field-input w-auto text-[12.5px]">{{ label(fieldOf(name)?.label, name) }}: {{ tx('all') }}</span>
                </div>

                <ul v-if="screen === 'mobile'" class="grid gap-2">
                    <li v-for="row in rows" :key="row.id" class="rounded-xl border border-line p-3 text-[13px]">
                        <div class="flex items-start gap-2">
                            <span class="min-w-0 flex-1 font-medium">{{ shown(fieldOf(view.title) ?? {}, row[view.title]) }}</span>
                            <AppBadge v-if="row.status" :tone="tone(row.status)">{{ stateLabel(row.status) }}</AppBadge>
                        </div>
                        <p v-if="row.number" dir="ltr" class="text-[11.5px] text-muted">{{ row.number }}</p>
                        <dl class="mt-1 grid gap-0.5 text-[12.5px]">
                            <div v-for="field in columns.filter((item) => item.name !== view.title)" :key="field.name" class="flex gap-2">
                                <dt class="text-muted">{{ label(field.label, field.name) }}</dt>
                                <dd class="ms-auto text-end">{{ shown(field, row[field.name]) }}</dd>
                            </div>
                        </dl>
                    </li>
                </ul>
                <div v-else class="overflow-x-auto">
                    <table class="w-full text-[13px]">
                        <thead>
                            <tr class="border-b border-line text-start text-[12px] text-muted">
                                <th v-if="view.numbered" class="px-2 py-2 text-start font-medium">{{ tx('number') }}</th>
                                <th v-for="field in columns" :key="field.name" class="px-2 py-2 font-medium" :class="field.type === 'money' ? 'text-end' : 'text-start'">{{ label(field.label, field.name) }}</th>
                                <th v-if="view.states.length" class="px-2 py-2 text-start font-medium">{{ tx('status') }}</th>
                                <th v-if="view.attachments" class="px-2 py-2"><span class="sr-only">{{ tx('files') }}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in rows" :key="row.id" class="border-b border-line/60 last:border-0">
                                <td v-if="view.numbered" dir="ltr" class="px-2 py-2 text-start text-muted">{{ row.number }}</td>
                                <td v-for="field in columns" :key="field.name" class="px-2 py-2" :class="[field.type === 'money' ? 'text-end tabular-nums' : '', field.name === view.title ? 'font-medium' : '']">{{ shown(field, row[field.name]) }}</td>
                                <td v-if="view.states.length" class="px-2 py-2"><AppBadge :tone="tone(row.status)">{{ stateLabel(row.status) }}</AppBadge></td>
                                <td v-if="view.attachments" class="px-2 py-2 text-muted"><Paperclip class="size-3.5" aria-hidden="true" /></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- The form -->
            <div class="card grid gap-3 p-4">
                <h3 class="text-[15px] font-semibold">{{ tx('new', { what: label(view.label, entity) }) }}</h3>
                <div class="grid gap-3" :class="screen === 'desktop' ? 'sm:grid-cols-2' : ''">
                    <label v-for="field in view.fields" :key="field.name" class="grid gap-1 text-[13px]" :class="field.type === 'long_text' && screen === 'desktop' ? 'sm:col-span-2' : ''">
                        <span class="font-medium">{{ label(field.label, field.name) }}<span v-if="field.required" class="text-bad" aria-hidden="true"> *</span></span>
                        <span v-if="field.type === 'boolean'" class="flex items-center gap-2"><input type="checkbox" :checked="sample[field.name]" disabled />{{ tx('yes') }}</span>
                        <select v-else-if="field.type === 'enum'" class="field-input" disabled>
                            <option v-for="(option, key) in field.options" :key="key" :selected="key === sample[field.name]">{{ label(option, key) }}</option>
                        </select>
                        <textarea v-else-if="field.type === 'long_text'" class="field-input" rows="2" readonly :value="sample[field.name]" />
                        <span v-else-if="field.type === 'money'" class="flex items-center gap-2">
                            <input class="field-input text-end" readonly :value="shown(field, sample[field.name])" />
                            <span class="text-[12px] text-muted">{{ tx('currency') }}</span>
                        </span>
                        <input v-else class="field-input" readonly :type="inputType(field)" :value="['integer', 'quantity', 'date'].includes(field.type) ? sample[field.name] : shown(field, sample[field.name])" />
                    </label>
                </div>
                <div class="flex flex-wrap justify-end gap-2 border-t border-line pt-3">
                    <span v-for="step in firstSteps" :key="step.key" class="rounded-lg border border-line px-3 py-1.5 text-[12.5px]">{{ label(step.label, step.key) }}</span>
                    <span class="rounded-lg bg-brand px-3 py-1.5 text-[12.5px] font-medium text-white">{{ tx('save') }}</span>
                </div>
            </div>
        </div>
    </section>
</template>
