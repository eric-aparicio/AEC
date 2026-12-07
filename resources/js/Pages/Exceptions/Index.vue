<template>
  <AuthenticatedLayout>
    <template #header>
      <h1 class="page-title">Exceptions</h1>
      <div class="topbar-actions">
        <Link v-if="$page.props.auth.canCreateExceptions" :href="route('exceptions.create')" class="btn btn-primary">+ New Exception</Link>
      </div>
    </template>

    <!-- Filter bar -->
    <div class="filter-bar">
      <input
        v-model="filters.search"
        type="text"
        placeholder="Search ID, title, justification..."
        class="filter-input filter-search"
        @keyup.enter="applyFilters"
      />
      <select v-model="filters.state" class="filter-select" @change="applyFilters">
        <option value="">All States</option>
        <option v-for="(label, key) in stateOptions" :key="key" :value="key">{{ label }}</option>
      </select>
      <select v-model="filters.type" class="filter-select" @change="applyFilters">
        <option value="">All Types</option>
        <option v-for="(label, key) in typeOptions" :key="key" :value="key">{{ label }}</option>
      </select>
      <select v-model="filters.criticality" class="filter-select" @change="applyFilters">
        <option value="">All Risk Levels</option>
        <option value="low">Low</option>
        <option value="medium">Medium</option>
        <option value="high">High</option>
        <option value="critical">Critical</option>
      </select>
      <select v-model="filters.environment" class="filter-select" @change="applyFilters">
        <option value="">All Environments</option>
        <option value="prod">Production</option>
        <option value="pre">Pre-production</option>
        <option value="qa">QA</option>
        <option value="dev">Development</option>
      </select>
      <input
        v-model="filters.tag"
        type="text"
        class="filter-select filter-tag"
        placeholder="Tag…"
        @keydown.enter="applyFilters"
        @change="applyFilters"
      />
      <button class="btn btn-ghost" @click="clearFilters">Clear</button>
    </div>

    <!-- Results summary -->
    <div class="results-summary">
      {{ exceptions.total }} exceptions
      <span v-if="hasFilters" class="text-muted">· filtered</span>
    </div>

    <!-- Main table -->
    <div class="table-container">
      <table class="data-table data-table-main">
        <thead>
          <tr>
            <th class="col-id">ID</th>
            <th class="col-title">Title</th>
            <th class="col-type">Type</th>
            <th class="col-state">State</th>
            <th class="col-risk">Risk</th>
            <th class="col-env">Env</th>
            <th class="col-expiry">Expires</th>
            <th class="col-requester">Requester</th>
            <th class="col-actions"></th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="exc in exceptions.data"
            :key="exc.id"
            :class="rowClass(exc)"
            @click="navigate(exc.id)"
            class="table-row-clickable"
          >
            <td class="mono text-xs">{{ exc.human_readable_id }}</td>
            <td>
              <span class="row-title">{{ exc.title }}</span>
              <span v-if="exc.is_break_glass" class="badge-glass">⚡ BREAK-GLASS</span>
              <span v-for="tag in (exc.tags ?? []).slice(0, 3)" :key="tag" class="tag-chip-sm" @click.stop="filterByTag(tag)">#{{ tag }}</span>
            </td>
            <td><TypeBadge :type="exc.type" /></td>
            <td><StateBadge :state="exc.state" /></td>
            <td><RiskBadge :level="exc.criticality" /></td>
            <td class="text-xs uppercase text-muted">{{ exc.environment }}</td>
            <td>
              <span :class="expiryClass(exc.date_end)">{{ formatDate(exc.date_end) }}</span>
            </td>
            <td class="text-sm">{{ exc.requester?.name }}</td>
            <td class="col-actions-cell" @click.stop>
              <Link :href="route('exceptions.show', exc.id)" class="btn btn-xs">View</Link>
            </td>
          </tr>
          <tr v-if="exceptions.data.length === 0">
            <td colspan="9" class="empty-state">No exceptions found matching your filters.</td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- Pagination -->
    <div class="pagination" v-if="exceptions.last_page > 1">
      <button
        v-for="link in exceptions.links"
        :key="link.label"
        class="pagination-btn"
        :class="{ active: link.active, disabled: !link.url }"
        @click="link.url && router.visit(link.url)"
        v-html="link.label"
      />
    </div>
  </AuthenticatedLayout>
</template>

<script setup>
import { ref, computed } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import TypeBadge  from '@/Components/TypeBadge.vue'
import StateBadge from '@/Components/StateBadge.vue'
import RiskBadge  from '@/Components/RiskBadge.vue'
import { formatDate, expiryClass } from '@/utils/dates.js'

const props = defineProps({
  exceptions: { type: Object, required: true },
  filters:    { type: Object, default: () => ({}) },
})

const emptyFilters = () => ({ search: '', state: '', type: '', criticality: '', environment: '', tag: '' })
const filters = ref({ ...emptyFilters(), ...props.filters })

const stateOptions = {
  draft: 'Draft', submitted: 'Submitted', under_review: 'Under Review',
  awaiting_approval: 'Awaiting Approval', approved: 'Approved',
  expiring_soon: 'Expiring Soon', expired: 'Expired',
  pending_closure: 'Pending Closure', closed: 'Closed',
  rejected: 'Rejected', revoked: 'Revoked', archived: 'Archived',
}

const typeOptions = {
  access_elevation: 'Access Elevation',
  mfa_exception:    'MFA Exception',
  vendor_access:    'Vendor Access',
  break_glass:      'Break-Glass',
  sod_exception:    'SoD Exception',
  shadow_it:        'Shadow IT',
  legacy_system:    'Legacy System',
}

const filterByTag = (tag) => { filters.value.tag = tag; applyFilters() }

const hasFilters = computed(() =>
  Object.values(filters.value).some(v => v && v !== '')
)

const applyFilters = () => {
  router.get(route('exceptions.index'), filters.value, { preserveState: true, replace: true })
}

const clearFilters = () => {
  filters.value = emptyFilters()
  applyFilters()
}

const navigate = (id) => router.visit(route('exceptions.show', id))

const rowClass = (exc) => ({
  'row-critical':      exc.criticality === 'critical',
  'row-break-glass':   exc.is_break_glass,
  'row-expiring':      exc.state === 'expiring_soon',
  'row-pending':       ['pending_closure', 'expired'].includes(exc.state),
})
</script>
