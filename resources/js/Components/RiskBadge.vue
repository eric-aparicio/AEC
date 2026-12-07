<template>
  <span class="badge" :class="badgeClass">{{ label }}</span>
</template>
<script setup>
import { computed } from 'vue'
import { t } from '@/i18n.js'
const props = defineProps({ level: String, size: { type: String, default: 'sm' } })
const map = { low: 'badge-risk-low', medium: 'badge-risk-medium', high: 'badge-risk-high', critical: 'badge-risk-critical' }
const labels = () => ({ low: t('Low'), medium: t('Medium'), high: t('High'), critical: t('Critical') })
const badgeClass = `${map[props.level] ?? 'badge-risk-low'} badge-${props.size}`
const label = computed(() => labels()[props.level] ?? props.level)
</script>
