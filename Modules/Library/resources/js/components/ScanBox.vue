<script setup>
import { nextTick, onBeforeUnmount, ref, useId, watch } from 'vue';
import { Camera, CameraOff, ScanLine } from 'lucide-vue-next';
import { AppButton } from '@/ui';
import { t } from '@/lib/i18n';
import { cleanCode } from '../lib';

/**
 * One box to read a code: a USB or Bluetooth scanner types it and presses
 * Enter, a person types it, or a phone's camera reads it (where the browser
 * can read barcodes itself; elsewhere the camera button is not shown and
 * the number is typed). Emits "code" with the tidied code.
 */
const props = defineProps({
    label: { type: String, required: true },
    placeholder: { type: String, default: '' },
    busy: Boolean,
    autofocus: Boolean,
});
const emit = defineEmits(['code']);

const id = useId();
const text = ref('');
const field = ref(null);
const video = ref(null);
const watching = ref(false);
const cameraError = ref('');
const canUseCamera = typeof globalThis.BarcodeDetector === 'function' && !!globalThis.navigator?.mediaDevices?.getUserMedia;
let stream = null;
let timer = null;

function send(value) {
    const code = cleanCode(value);
    if (!code || props.busy) return;
    text.value = '';
    emit('code', code);
}

async function startCamera() {
    cameraError.value = '';
    try {
        stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false });
        watching.value = true;
        await nextTick();
        video.value.srcObject = stream;
        await video.value.play();
        const detector = new globalThis.BarcodeDetector();
        timer = setInterval(async () => {
            if (!video.value || props.busy) return;
            try {
                const [found] = await detector.detect(video.value);
                if (found?.rawValue) {
                    stopCamera();
                    send(found.rawValue);
                }
            } catch {
                // A frame that could not be read: try the next one.
            }
        }, 300);
    } catch {
        stopCamera();
        cameraError.value = t('library.scan.camera_denied');
    }
}

function stopCamera() {
    clearInterval(timer);
    timer = null;
    stream?.getTracks().forEach((track) => track.stop());
    stream = null;
    watching.value = false;
}

function focus() {
    field.value?.focus();
}

watch(() => props.busy, (busy) => {
    if (!busy) setTimeout(focus, 0);
});
onBeforeUnmount(stopCamera);
defineExpose({ focus });
</script>

<template>
    <div class="space-y-2">
        <form class="flex gap-2" @submit.prevent="send(text)">
            <label class="sr-only" :for="id">{{ label }}</label>
            <div class="relative min-w-0 flex-1">
                <ScanLine class="pointer-events-none absolute inset-y-0 start-3 my-auto size-5 text-muted" aria-hidden="true" />
                <input
                    :id="id"
                    ref="field"
                    v-model="text"
                    class="field-input h-12 ps-10 text-[16px] tabular"
                    :placeholder="placeholder || label"
                    autocomplete="off"
                    autocapitalize="characters"
                    spellcheck="false"
                    enterkeyhint="go"
                    maxlength="50"
                    :autofocus="autofocus"
                />
            </div>
            <AppButton type="submit" variant="primary" class="h-12" :loading="busy">{{ t('library.scan.go') }}</AppButton>
            <AppButton v-if="canUseCamera" type="button" class="h-12" :icon="watching ? CameraOff : Camera" :aria-label="watching ? t('library.scan.camera_stop') : t('library.scan.camera')" @click="watching ? stopCamera() : startCamera()" />
        </form>
        <div v-if="watching" class="overflow-hidden rounded-xl border border-line bg-black">
            <video ref="video" class="aspect-video w-full object-cover" muted playsinline />
            <p class="bg-surface px-3 py-2 text-[12.5px] text-muted">{{ t('library.scan.camera_hint') }}</p>
        </div>
        <p v-if="cameraError" class="text-[12.5px] text-warn" role="alert">{{ cameraError }}</p>
    </div>
</template>
