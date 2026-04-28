<template>
  <span class="badge" :class="badgeClass">{{ label }}</span>
</template>
<script setup>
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
const labels = {
  draft: 'Draft', submitted: 'Submitted', under_review: 'Under Review',
  awaiting_approval: 'Awaiting Approval', approved: 'Approved',
  expiring_soon: 'Expiring Soon', extension_requested: 'Extension Requested',
  extension_approved: 'Extension Approved', extension_rejected: 'Ext. Rejected',
  expired: 'Expired', pending_closure: 'Pending Closure',
  closed: 'Closed', rejected: 'Rejected', revoked: 'Revoked', archived: 'Archived',
}
const badgeClass = map[props.state] ?? 'badge-state-draft'
const label = labels[props.state] ?? props.state
</script>
