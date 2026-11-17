<script setup>
import { nextTick, onBeforeUnmount, ref, useId } from 'vue';
import { Camera, CameraOff, ScanLine } from 'lucide-vue-next';
import { AppButton } from '@/ui';
import { t } from '@/lib/i18n';
import { cleanTag } from '../lib';

/**
 * Find an asset by its tag: a scanner types the QR's text and presses Enter,
 * a person types the tag, or a phone's camera reads the printed QR (where
 * the browser can read codes itself; elsewhere the camera button is not
 * shown). Emits "tag" with the tidied tag.
 */
const props = defineProps({ busy: Boolean });
const emit = defineEmits(['tag']);

const id = useId();
const text = ref('');
const video = ref(null);
const watching = ref(false);
const cameraError = ref('');
const canUseCamera = typeof globalThis.BarcodeDetector === 'function' && !!globalThis.navigator?.mediaDevices?.getUserMedia;
let stream = null;
let timer = null;

function send(value) {
    const tag = cleanTag(value);
    if (!tag || props.busy) return;
    text.value = '';
    emit('tag', tag);
}

async function startCamera() {
    cameraError.value = '';
    try {
        stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false });
        watching.value = true;
        await nextTick();
        video.value.srcObject = stream;
        await video.value.play();
        const detector = new globalThis.BarcodeDetector({ formats: ['qr_code'] });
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
        cameraError.value = t('fixed_assets.scan.camera_denied');
    }
}

function stopCamera() {
    clearInterval(timer);
    timer = null;
    stream?.getTracks().forEach((track) => track.stop());
    stream = null;
    watching.value = false;
}

onBeforeUnmount(stopCamera);
</script>

<template>
    <div class="space-y-2">
        <form class="flex gap-2" @submit.prevent="send(text)">
            <label class="sr-only" :for="id">{{ t('fixed_assets.scan.label') }}</label>
            <div class="relative min-w-0 flex-1">
                <ScanLine class="pointer-events-none absolute inset-y-0 start-3 my-auto size-4 text-muted" aria-hidden="true" />
                <input :id="id" v-model="text" class="field-input ps-9 tabular" :placeholder="t('fixed_assets.scan.label')" autocomplete="off" autocapitalize="characters" spellcheck="false" enterkeyhint="go" maxlength="40" />
            </div>
            <AppButton type="submit" :loading="busy">{{ t('fixed_assets.scan.go') }}</AppButton>
            <AppButton v-if="canUseCamera" type="button" :icon="watching ? CameraOff : Camera" :aria-label="watching ? t('fixed_assets.scan.camera_stop') : t('fixed_assets.scan.camera')" @click="watching ? stopCamera() : startCamera()" />
        </form>
        <div v-if="watching" class="overflow-hidden rounded-xl border border-line bg-black">
            <video ref="video" class="aspect-video w-full object-cover" muted playsinline />
            <p class="bg-surface px-3 py-2 text-[12.5px] text-muted">{{ t('fixed_assets.scan.camera_hint') }}</p>
        </div>
        <p v-if="cameraError" class="text-[12.5px] text-warn" role="alert">{{ cameraError }}</p>
    </div>
</template>
