<script setup>
import { onMounted, onUnmounted, watch } from 'vue';
import { t } from '@/i18n.js';

const props = defineProps({
    show:      { type: Boolean, default: false },
    closeable: { type: Boolean, default: true },
});

const emit = defineEmits(['close']);

const close = () => {
    if (props.closeable) emit('close');
};

const closeOnEscape = (e) => {
    if (e.key === 'Escape' && props.show) {
        e.preventDefault();
        close();
    }
};

onMounted(() => document.addEventListener('keydown', closeOnEscape));
onUnmounted(() => {
    document.removeEventListener('keydown', closeOnEscape);
    document.body.style.overflow = '';
});

watch(() => props.show, (val) => {
    document.body.style.overflow = val ? 'hidden' : '';
});
</script>

<template>
    <Teleport to="body">
        <Transition name="modal-fade">
            <div v-if="show" class="modal-backdrop" @click.self="close">
                <div class="modal-box" role="dialog" aria-modal="true">
                    <!-- Header -->
                    <div class="modal-header">
                        <h3 class="modal-title"><slot name="title" /></h3>
                        <button v-if="closeable" class="modal-close-btn" @click="close" :title="t('Close')">×</button>
                    </div>
                    <!-- Body -->
                    <div class="modal-body">
                        <slot />
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>

