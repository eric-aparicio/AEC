<template>
  <Link :href="href" class="nav-item" :class="{ 'nav-item-active': active }">
    <span class="nav-icon">{{ iconMap[icon] ?? '·' }}</span>
    <span class="nav-label"><slot /></span>
    <slot name="badge" />
  </Link>
</template>
<script setup>
import { Link } from '@inertiajs/vue3'
defineProps({ href: String, active: Boolean, icon: String })
const iconMap = {
  grid: '⊞', 'shield-alert': '🛡', 'check-circle': '✓',
  'file-search': '🔍', settings: '⚙', user: '👤',
}
</script>
