<script setup>
import { i18n, t } from '@/lib/i18n';
import { labelOf } from '@/lib/studio';

/**
 * What the module will have, as its manifest will say (read only: the
 * generator makes them from the blueprint). Shown for the last save.
 */
defineProps({ blueprint: { type: Object, required: true }, summary: { type: Object, default: null }, dirty: Boolean });
</script>

<template>
    <section class="grid gap-4">
        <p v-if="dirty" class="card p-4 text-[13px] text-warn">{{ t('studio.access.stale') }}</p>
        <p v-if="!summary" class="card p-5 text-[13.5px] text-muted">{{ t('studio.access.none') }}</p>
        <template v-else>
            <div class="grid gap-4 md:grid-cols-2">
                <div class="card p-5">
                    <h3 class="text-[14px] font-semibold">{{ t('studio.access.permissions') }}</h3>
                    <p class="mt-1 text-[12.5px] text-muted">{{ t('studio.access.permissions_text') }}</p>
                    <ul class="mt-3 grid gap-1.5 text-[13px]">
                        <li v-for="permission in summary.permissions" :key="permission" class="flex flex-wrap items-center gap-2">
                            <code dir="ltr" class="rounded bg-subtle px-1.5 py-0.5 text-[12px]">{{ permission }}</code>
                            <span class="text-muted">{{ t(`studio.access.permission.${permission.split('.').pop()}`) }}</span>
                        </li>
                    </ul>
                </div>
                <div class="card p-5">
                    <h3 class="text-[14px] font-semibold">{{ t('studio.access.menu') }}</h3>
                    <p class="mt-1 text-[12.5px] text-muted">{{ t('studio.access.menu_text', { icon: blueprint.icon ?? 'package' }) }}</p>
                    <ul class="mt-3 grid gap-1.5 text-[13px]">
                        <li v-for="item in summary.menu" :key="item.key" class="flex flex-wrap items-center gap-2">
                            <span>{{ labelOf(item.label, i18n.locale) || item.key }}</span>
                            <code dir="ltr" class="text-[12px] text-faint">{{ item.route }}</code>
                        </li>
                    </ul>
                </div>
            </div>
            <div class="grid gap-4 md:grid-cols-2">
                <div class="card p-5">
                    <h3 class="text-[14px] font-semibold">{{ t('studio.access.rules') }}</h3>
                    <ul class="mt-3 grid gap-1.5 text-[13px]">
                        <li v-for="rule in summary.rules" :key="rule.key" class="flex flex-wrap items-center gap-2">
                            <code dir="ltr" class="rounded bg-subtle px-1.5 py-0.5 text-[12px]">{{ rule.key }}</code>
                            <span class="text-muted">{{ t(`studio.access.rule_from.${rule.from}`) }}</span>
                        </li>
                        <li v-if="!summary.rules.length" class="text-muted">{{ t('studio.access.nothing') }}</li>
                    </ul>
                </div>
                <div class="card p-5">
                    <h3 class="text-[14px] font-semibold">{{ t('studio.access.links') }}</h3>
                    <dl class="mt-3 grid gap-2 text-[13px]">
                        <dt class="text-muted">{{ t('studio.access.events') }}</dt>
                        <dd class="flex flex-wrap gap-1.5"><code v-for="event in summary.events" :key="event" dir="ltr" class="rounded bg-subtle px-1.5 py-0.5 text-[12px]">{{ event }}</code><span v-if="!summary.events.length">—</span></dd>
                        <dt class="text-muted">{{ t('studio.access.portal_kinds') }}</dt>
                        <dd class="flex flex-wrap gap-1.5"><code v-for="kind in summary.portal_kinds" :key="kind" dir="ltr" class="rounded bg-subtle px-1.5 py-0.5 text-[12px]">{{ kind }}</code><span v-if="!summary.portal_kinds.length">—</span></dd>
                        <dt class="text-muted">{{ t('studio.access.posting_keys') }}</dt>
                        <dd class="flex flex-wrap gap-1.5"><code v-for="key in summary.posting_keys" :key="key.key" dir="ltr" class="rounded bg-subtle px-1.5 py-0.5 text-[12px]">{{ key.key }} ({{ t(`studio.account_types.${key.type}`) }})</code><span v-if="!summary.posting_keys.length">—</span></dd>
                    </dl>
                </div>
            </div>
        </template>
    </section>
</template>
