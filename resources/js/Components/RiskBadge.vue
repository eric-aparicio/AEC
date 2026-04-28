<template>
  <span class="badge" :class="badgeClass">{{ label }}</span>
</template>
<script setup>
const props = defineProps({ level: String, size: { type: String, default: 'sm' } })
const map = { low: 'badge-risk-low', medium: 'badge-risk-medium', high: 'badge-risk-high', critical: 'badge-risk-critical' }
const labels = { low: 'Low', medium: 'Medium', high: 'High', critical: 'Critical' }
const badgeClass = `${map[props.level] ?? 'badge-risk-low'} badge-${props.size}`
const label = labels[props.level] ?? props.level
</script>
