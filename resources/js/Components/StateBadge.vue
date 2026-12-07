<template>
  <span class="badge" :class="badgeClass">{{ label }}</span>
</template>
<script setup>
import { computed } from 'vue'
import { t } from '@/i18n.js'
const props = defineProps({ state: String })
const map = {
  draft:               'badge-state-draft',
  submitted:           'badge-state-submitted',
  under_review:        'badge-state-review',
  awaiting_approval:   'badge-state-review',
  approved:            'badge-state-approved',
  expiring_soon:       'badge-state-expiring',
  extension_requested: 'badge-state-review',
  extension_approved:  'badge-state-approved',
  extension_rejected:  'badge-state-rejected',
  expired:             'badge-state-expired',
  pending_closure:     'badge-state-expiring',
  closed:              'badge-state-closed',
  rejected:            'badge-state-rejected',
  revoked:             'badge-state-rejected',
  archived:            'badge-state-archived',
}
const labels = () => ({
  draft: t('Draft'), submitted: t('Submitted'), under_review: t('Under Review'),
  awaiting_approval: t('Awaiting Approval'), approved: t('Approved'),
  expiring_soon: t('Expiring Soon'), extension_requested: t('Extension Requested'),
  extension_approved: t('Extension Approved'), extension_rejected: t('Ext. Rejected'),
  expired: t('Expired'), pending_closure: t('Pending Closure'),
  closed: t('Closed'), rejected: t('Rejected'), revoked: t('Revoked'), archived: t('Archived'),
})
const badgeClass = map[props.state] ?? 'badge-state-draft'
const label = computed(() => labels()[props.state] ?? props.state)
</script>
