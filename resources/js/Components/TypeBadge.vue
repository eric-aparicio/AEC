<template>
  <span class="badge badge-type">{{ label }}</span>
</template>
<script setup>
import { computed } from 'vue'
import { t } from '@/i18n.js'
const props = defineProps({ type: String })
const labels = () => ({
  access_elevation: t('Access Elevation'),
  mfa_exception:    t('MFA Exception'),
  vendor_access:    t('Vendor Access'),
  break_glass:      t('Break-Glass'),
  sod_exception:    t('SoD Exception'),
  shadow_it:        t('Shadow IT'),
  legacy_system:    t('Legacy System'),
})
const label = computed(() => labels()[props.type] ?? props.type)
</script>
