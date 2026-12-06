<script setup>
import { computed } from 'vue';
import { companyPaper } from '@/lib/paper';

/**
 * The head of a company's paper (invoice, receipt, slip, report): its own
 * logo, name, address, contacts and registration numbers, from General
 * settings. `name` is used where no company is known (a group).
 */
const props = defineProps({
    name: { type: String, default: '' },
    // A branch or department under the company's name.
    unit: { type: String, default: null },
    // A till receipt: everything in the middle.
    center: Boolean,
    // An A4 paper to keep (report card, lab report): a bigger logo and name.
    large: Boolean,
    // The paper's own language, when it is not the screen's.
    locale: { type: String, default: undefined },
    // Other values than the saved ones (the preview in General settings).
    source: { type: Object, default: undefined },
});

const paper = computed(() => companyPaper(props.source, props.locale || undefined));
</script>

<template>
    <div class="min-w-0 flex-1" :class="center ? 'text-center font-sans' : 'flex items-start gap-3'">
        <img v-if="paper?.logo" :src="paper.logo" alt="" class="w-auto" :class="[large ? 'h-14' : 'h-10', center ? 'mx-auto mb-1' : '']" />
        <div class="min-w-0">
            <p class="font-semibold" :class="large ? 'text-[19px] leading-tight' : 'text-[16px]'">{{ paper?.name || name }}</p>
            <p v-if="unit" class="text-[13px]">{{ unit }}</p>
            <!-- Faded, not a theme colour: white papers stay readable in the dark theme. -->
            <div class="text-[12px] opacity-75">
                <p v-if="paper?.address" class="whitespace-pre-line">{{ paper.address }}</p>
                <p v-if="paper?.contacts">{{ paper.contacts }}</p>
                <p v-if="paper?.registrations">{{ paper.registrations }}</p>
            </div>
        </div>
    </div>
</template>
