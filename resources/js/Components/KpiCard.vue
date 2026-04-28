<template>
  <div class="kpi-card" :class="`kpi-${color}${urgent ? ' kpi-urgent' : ''}`">
    <div class="kpi-label">{{ label }}</div>
    <div class="kpi-value">{{ value }}</div>
    <div class="kpi-icon">{{ iconMap[icon] ?? '' }}</div>
  </div>
</template>
<script setup>
defineProps({
  label:  { type: String, required: true },
  value:  { type: Number, required: true },
  color:  { type: String, default: 'blue' },
  icon:   { type: String, default: 'shield' },
  urgent: { type: Boolean, default: false },
})
const iconMap = {
  shield: '🛡', clock: '⏱', hourglass: '⌛',
  'folder-open': '📂', 'alert-triangle': '⚠',
  zap: '⚡', 'check-circle': '✓', 'shield-alert': '🚨',
}
</script>
