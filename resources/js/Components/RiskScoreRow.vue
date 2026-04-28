<template>
  <div class="risk-score-row">
    <span class="risk-score-label">{{ label }}</span>
    <div class="risk-score-bar-wrap">
      <div class="risk-score-bar" :style="{ width: pct + '%' }" :class="barClass"></div>
    </div>
    <span class="risk-score-num">{{ score }}/{{ max }}</span>
  </div>
</template>
<script setup>
import { computed } from 'vue'
const props = defineProps({ label: String, score: Number, max: Number })
const pct = computed(() => Math.round((props.score / props.max) * 100))
const barClass = computed(() => {
  if (pct.value >= 80) return 'bar-critical'
  if (pct.value >= 60) return 'bar-high'
  if (pct.value >= 40) return 'bar-medium'
  return 'bar-low'
})
</script>
