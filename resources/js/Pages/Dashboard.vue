<template>
  <AuthenticatedLayout>
    <template #header>
      <h1 class="page-title">Dashboard</h1>
      <div class="topbar-actions">
        <Link v-if="$page.props.auth.canCreateExceptions" :href="route('exceptions.create')" class="btn btn-primary">
          + New Exception
        </Link>
      </div>
    </template>

    <!-- KPI Strip -->
    <div class="kpi-grid">
      <KpiCard
        label="Active Exceptions"
        :value="stats.active"
        color="blue"
        icon="shield"
      />
      <KpiCard
        label="Expiring ≤ 7 days"
        :value="stats.expiring_soon"
        color="amber"
        icon="clock"
      />
      <KpiCard
        label="Pending Approval"
        :value="stats.pending_approval"
        color="violet"
        icon="hourglass"
      />
      <KpiCard
        label="Pending Closure"
        :value="stats.pending_closure"
        color="slate"
        icon="folder-open"
      />
      <KpiCard
        label="Critical Active"
        :value="stats.critical_active"
        color="red"
        icon="alert-triangle"
      />
      <KpiCard
        v-if="stats.break_glass_unreviewed > 0"
        label="Break-Glass Unreviewed"
        :value="stats.break_glass_unreviewed"
        color="red"
        icon="zap"
        urgent
      />
    </div>

    <!-- Role-specific focus -->
    <div class="panel focus-panel" v-if="focus">
      <div class="panel-header">
        <h2 class="panel-title">{{ focusTitle }}</h2>
        <Link v-if="focus.kind === 'auditor'" :href="route('audit.index')" class="panel-link">Open audit log →</Link>
        <Link v-else-if="focus.kind === 'platform'" :href="route('platform.tenants.index')" class="panel-link">Manage organizations →</Link>
        <Link v-else-if="focus.kind === 'admin'" :href="route('admin.organization.edit')" class="panel-link">Organization settings →</Link>
      </div>

      <!-- Counters -->
      <div v-if="focus.counts" class="focus-counts">
        <div v-for="(value, key) in focus.counts" :key="key" class="focus-count">
          <div class="focus-count-value">{{ value }}</div>
          <div class="focus-count-label">{{ countLabels[key] ?? key }}</div>
        </div>
      </div>

      <!-- Audit chain -->
      <div v-if="focus.chain" class="focus-chain" :class="focus.chain.intact ? 'chain-ok' : 'chain-bad'">
        <strong>{{ focus.chain.intact ? '✓ Audit chain intact' : '✗ Audit chain broken' }}</strong>
        <span> · {{ focus.chain.total }} entries verified<template v-if="!focus.chain.intact">, {{ focus.chain.corrupted.length }} tampered</template></span>
      </div>

      <!-- Exceptions by state -->
      <div v-if="focus.byState" class="focus-states">
        <Link
          v-for="(total, state) in focus.byState"
          :key="state"
          :href="route('exceptions.index', { state })"
          class="focus-state"
        >
          <StateBadge :state="state" /> <span class="focus-state-total">{{ total }}</span>
        </Link>
      </div>

      <!-- Plan usage -->
      <div v-if="focus.usage" class="focus-usage">
        <div v-for="u in focus.usage" :key="u.label" class="usage-row">
          <div class="usage-label"><span>{{ u.label }}</span><span class="text-muted">{{ u.used }} / {{ u.max }}</span></div>
          <div class="usage-bar"><div class="usage-fill" :class="{ 'usage-high': u.used / u.max >= 0.8 }" :style="{ width: Math.min(100, (u.used / Math.max(1, u.max)) * 100) + '%' }"></div></div>
        </div>
      </div>

      <!-- Action items -->
      <template v-if="focus.items">
        <div v-if="focus.items.length === 0" class="focus-empty">Nothing needs your attention right now.</div>
        <ul v-else class="focus-items">
          <li v-for="item in focus.items" :key="item.id + item.reason" class="focus-item" :class="`tone-${item.tone ?? 'default'}`">
            <Link :href="route('exceptions.show', item.id)" class="focus-item-link">
              <span class="mono text-muted">{{ item.human_readable_id }}</span>
              <span class="focus-item-title">{{ item.title }}</span>
              <span class="focus-item-reason">{{ item.reason }}</span>
            </Link>
          </li>
        </ul>
      </template>
    </div>

    <!-- Two-column panels -->
    <div class="dashboard-panels">
      <!-- Pending approvals (if user can approve) -->
      <div class="panel" v-if="pendingApprovals.length > 0">
        <div class="panel-header">
          <h2 class="panel-title">Pending Your Approval</h2>
          <Link :href="route('approvals.index')" class="panel-link">View all →</Link>
        </div>
        <table class="data-table compact">
          <thead>
            <tr>
              <th>ID</th>
              <th>Title</th>
              <th>Risk</th>
              <th>Requester</th>
              <th>Expires</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="step in pendingApprovals" :key="step.id">
              <td class="mono">{{ step.exception_request?.human_readable_id }}</td>
              <td>{{ step.exception_request?.title }}</td>
              <td>
                <RiskBadge :level="step.exception_request?.criticality" />
              </td>
              <td>{{ step.exception_request?.requester?.name }}</td>
              <td>{{ formatDate(step.exception_request?.date_end) }}</td>
              <td>
                <Link :href="route('exceptions.show', step.exception_request_id)" class="btn btn-xs">
                  Review
                </Link>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- Expiring soon -->
      <div class="panel" :class="{ 'panel-full': pendingApprovals.length === 0 }" v-if="expiring.length > 0">
        <div class="panel-header">
          <h2 class="panel-title">Expiring Soon</h2>
          <Link
            :href="route('exceptions.index', { state: 'expiring_soon' })"
            class="panel-link"
          >
            View all →
          </Link>
        </div>
        <table class="data-table compact">
          <thead>
            <tr>
              <th>ID</th>
              <th>Title</th>
              <th>Expires</th>
              <th>Risk</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="exc in expiring" :key="exc.id" :class="{ 'row-urgent': daysUntil(exc.date_end) <= 1 }">
              <td class="mono">{{ exc.human_readable_id }}</td>
              <td>{{ exc.title }}</td>
              <td>
                <span :class="expiryClass(exc.date_end)">
                  {{ formatDate(exc.date_end) }}
                  ({{ daysUntil(exc.date_end) }}d)
                </span>
              </td>
              <td><RiskBadge :level="exc.criticality" /></td>
              <td>
                <Link :href="route('exceptions.show', exc.id)" class="btn btn-xs">View</Link>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- Recent exceptions -->
      <div class="panel panel-full">
        <div class="panel-header">
          <h2 class="panel-title">Recent Exceptions</h2>
          <Link :href="route('exceptions.index')" class="panel-link">View all →</Link>
        </div>
        <table class="data-table">
          <thead>
            <tr>
              <th>ID</th>
              <th>Title</th>
              <th>Type</th>
              <th>State</th>
              <th>Risk</th>
              <th>Expires</th>
              <th>Updated</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="exc in recent" :key="exc.id">
              <td>
                <Link :href="route('exceptions.show', exc.id)" class="link-id mono">
                  {{ exc.human_readable_id }}
                </Link>
              </td>
              <td>{{ exc.title }}</td>
              <td><TypeBadge :type="exc.type" /></td>
              <td><StateBadge :state="exc.state" /></td>
              <td><RiskBadge :level="exc.criticality" /></td>
              <td>{{ formatDate(exc.date_end) }}</td>
              <td class="text-muted">{{ formatRelative(exc.updated_at) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </AuthenticatedLayout>
</template>

<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import KpiCard    from '@/Components/KpiCard.vue'
import RiskBadge  from '@/Components/RiskBadge.vue'
import StateBadge from '@/Components/StateBadge.vue'
import TypeBadge  from '@/Components/TypeBadge.vue'
import { formatDate, formatRelative, daysUntil, expiryClass } from '@/utils/dates.js'

const props = defineProps({
  focus:            { type: Object, default: null },
  stats:            { type: Object, required: true },
  recent:           { type: Array, default: () => [] },
  expiring:         { type: Array, default: () => [] },
  pendingApprovals: { type: Array, default: () => [] },
})

const focusTitle = computed(() => ({
  requester: 'My requests',
  reviewer:  'Your work queue',
  admin:     'Your work queue · plan usage',
  auditor:   'Compliance overview · last 30 days',
  platform:  'Platform overview',
}[props.focus?.kind] ?? 'Overview'))

const countLabels = {
  draft: 'Drafts', in_approval: 'In approval', active: 'Active', rejected: 'Rejected',
  events_30d: 'Audit events', break_glass_30d: 'Break-glass', risk_overrides: 'Risk overrides', revoked_30d: 'Revocations',
  tenants: 'Organizations', active_tenants: 'Active orgs', users: 'Users', exceptions: 'Exceptions',
}
</script>
