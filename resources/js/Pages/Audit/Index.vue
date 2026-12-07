<template>
  <AuthenticatedLayout>
    <template #header>
      <h1 class="page-title">{{ t('Audit log') }}</h1>
      <div class="topbar-actions">
        <a :href="exportUrl" class="btn btn-secondary btn-sm">⬇ {{ t('Export CSV') }}</a>
      </div>
    </template>

    <!-- Hash chain integrity -->
    <div v-if="chain" class="flash" :class="chain.intact ? 'flash-success' : 'flash-error'" style="margin-bottom:16px">
      <span v-if="chain.intact">🔒 {{ t('Hash chain intact · :count entries verified (SHA-256)', { count: chain.total }) }}</span>
      <span v-else>⚠ {{ chain.corrupted.length === 1
        ? t('Hash chain broken: 1 tampered entry (IDs :ids)', { ids: chain.corrupted.slice(0, 10).join(', ') })
        : t('Hash chain broken: :count tampered entries (IDs :ids)', { count: chain.corrupted.length, ids: chain.corrupted.slice(0, 10).join(', ') }) }}</span>
    </div>

    <!-- Filter bar -->
    <div class="filter-bar">
      <select v-model="filters.entity_type" class="filter-select" @change="applyFilters">
        <option value="">{{ t('All entity types') }}</option>
        <option value="exception_request">{{ t('Exception request') }}</option>
        <option value="approval_step">{{ t('Approval step') }}</option>
        <option value="audit_log">{{ t('Audit log') }}</option>
      </select>
      <input
        v-model="filters.action"
        type="text"
        :placeholder="t('Filter by action...')"
        class="filter-input"
        @keyup.enter="applyFilters"
      />
      <input
        v-model="filters.from"
        type="datetime-local"
        class="filter-input"
        @change="applyFilters"
      />
      <input
        v-model="filters.to"
        type="datetime-local"
        class="filter-input"
        @change="applyFilters"
      />
      <button class="btn btn-ghost" @click="clearFilters">{{ t('Clear') }}</button>
    </div>

    <!-- Log table -->
    <div class="table-container">
      <table class="data-table">
        <thead>
          <tr>
            <th class="col-time">{{ t('Time') }}</th>
            <th>{{ t('Actor') }}</th>
            <th>{{ t('Action') }}</th>
            <th>{{ t('Entity') }}</th>
            <th>{{ t('Entity ID') }}</th>
            <th>{{ t('IP') }}</th>
            <th>{{ t('Details') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="log in logs" :key="log.id" class="audit-row">
            <td class="text-xs text-muted mono">{{ formatRelative(log.created_at) }}</td>
            <td class="text-sm">{{ log.actor?.name ?? t('System') }}</td>
            <td>
              <span class="audit-action-badge" :class="actionBadgeClass(log.action)">
                {{ formatAction(log.action) }}
              </span>
            </td>
            <td class="text-xs text-muted uppercase">{{ formatAction(log.entity_type) }}</td>
            <td class="mono text-xs text-muted">{{ log.entity_id?.slice(0, 8) }}…</td>
            <td class="text-xs text-muted mono">{{ log.actor_ip ?? '—' }}</td>
            <td class="text-xs">
              <button
                v-if="log.new_value || log.old_value"
                @click="openDetail(log)"
                class="btn btn-ghost btn-xs"
              >{{ t('View') }}</button>
            </td>
          </tr>
          <tr v-if="logs.length === 0">
            <td colspan="7" class="empty-state">{{ t('No audit events found matching your filters.') }}</td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- Load more -->
    <div class="audit-load-more" v-if="nextCursor">
      <button class="btn btn-secondary" @click="loadMore">{{ t('Load more') }}</button>
    </div>

    <!-- Detail Modal -->
    <Modal :show="showDetail" @close="showDetail = false">
      <template #title>{{ t('Audit event detail') }}</template>
      <div v-if="selectedLog">
        <div class="audit-detail-row">
          <span class="audit-detail-label">{{ t('Action') }}</span>
          <span class="audit-detail-value">{{ formatAction(selectedLog.action) }}</span>
        </div>
        <div class="audit-detail-row">
          <span class="audit-detail-label">{{ t('Actor') }}</span>
          <span class="audit-detail-value">{{ selectedLog.actor?.name ?? t('System') }}</span>
        </div>
        <div class="audit-detail-row">
          <span class="audit-detail-label">{{ t('Timestamp') }}</span>
          <span class="audit-detail-value mono">{{ selectedLog.created_at }}</span>
        </div>
        <div v-if="selectedLog.old_value" class="audit-detail-row">
          <span class="audit-detail-label">{{ t('Before') }}</span>
          <pre class="audit-json">{{ JSON.stringify(selectedLog.old_value, null, 2) }}</pre>
        </div>
        <div v-if="selectedLog.new_value" class="audit-detail-row">
          <span class="audit-detail-label">{{ t('After') }}</span>
          <pre class="audit-json">{{ JSON.stringify(selectedLog.new_value, null, 2) }}</pre>
        </div>
        <div class="audit-detail-row">
          <span class="audit-detail-label">{{ t('Hash') }}</span>
          <span class="audit-detail-value mono text-xs text-muted">{{ selectedLog.hash }}</span>
        </div>
      </div>
      <div class="modal-actions">
        <button class="btn btn-ghost" @click="showDetail = false">{{ t('Close') }}</button>
      </div>
    </Modal>
  </AuthenticatedLayout>
</template>

<script setup>
import { ref, computed } from 'vue'
import { router } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import Modal from '@/Components/Modal.vue'
import { formatRelative } from '@/utils/dates.js'
import { t } from '@/i18n.js'

const props = defineProps({
  logs:       { type: Array, default: () => [] },
  nextCursor: { type: [Number, String, null], default: null },
  chain:      { type: Object, default: null },
  filters:    { type: Object, default: () => ({}) },
})

const emptyFilters = () => ({ entity_type: '', action: '', from: '', to: '' })
const filters = ref({ ...emptyFilters(), ...props.filters })

const exportUrl = computed(() => {
  const params = new URLSearchParams(filters.value).toString()
  return route('audit.export') + (params ? `?${params}` : '')
})

const applyFilters = () => {
  router.get(route('audit.index'), filters.value, { preserveState: true, replace: true })
}

const clearFilters = () => {
  filters.value = emptyFilters()
  applyFilters()
}

const loadMore = () => {
  router.get(route('audit.index'), { ...filters.value, cursor: props.nextCursor }, {
    preserveState: true,
    preserveScroll: true,
  })
}

// Detail modal
const showDetail  = ref(false)
const selectedLog = ref(null)

const openDetail = (log) => {
  selectedLog.value = log
  showDetail.value  = true
}

const formatAction = (action) => t((action ?? '').replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase()))

const actionBadgeClass = (action) => {
  if (['created', 'submitted'].includes(action)) return 'audit-badge-create'
  if (['approved', 'closed'].includes(action))   return 'audit-badge-success'
  if (['revoked', 'rejected'].includes(action))  return 'audit-badge-danger'
  if (['break_glass_activated'].includes(action)) return 'audit-badge-warning'
  if (['export_generated'].includes(action))     return 'audit-badge-info'
  return 'audit-badge-default'
}
</script>
