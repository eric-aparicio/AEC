<template>
  <span class="badge badge-type">{{ label }}</span>
</template>
<script setup>
const props = defineProps({ type: String })
const labels = {
  access_elevation: 'Access Elevation',
  mfa_exception:    'MFA Exception',
  vendor_access:    'Vendor Access',
  break_glass:      'Break-Glass',
  sod_exception:    'SoD Exception',
  shadow_it:        'Shadow IT',
  legacy_system:    'Legacy System',
}
const label = labels[props.type] ?? props.type
</script>
