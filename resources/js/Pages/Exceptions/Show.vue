<template>
  <AuthenticatedLayout>
    <template #header>
      <div class="breadcrumb">
        <Link :href="route('exceptions.index')">Exceptions</Link>
        <span class="breadcrumb-sep">/</span>
        <span>{{ exception.human_readable_id }}</span>
      </div>
      <div class="topbar-actions">
        <!-- Context actions based on state -->
        <button
          v-if="exception.state === 'draft'"
          @click="submitForApproval"
          class="btn btn-primary"
          :disabled="submitForm.processing"
        >
          {{ submitForm.processing ? 'Submitting…' : 'Submit for Approval' }}
        </button>
        <button
          v-if="canRevoke"
          @click="showRevokeModal = true"
          class="btn btn-danger"
        >Revoke</button>
        <button
          v-if="exception.state === 'pending_closure'"
          @click="showCloseModal = true"
          class="btn btn-secondary"
        >Close Exception</button>
      </div>
    </template>

    <div class="detail-layout">
      <!-- Left: main detail -->
      <div class="detail-main">
        <!-- Header card -->
        <div class="detail-card">
          <div class="detail-header-row">
            <div>
              <span class="detail-id mono">{{ exception.human_readable_id }}</span>
              <span v-if="exception.is_break_glass" class="badge-glass ml-2">⚡ BREAK-GLASS</span>
            </div>
            <div class="badge-group">
              <StateBadge :state="exception.state" />
              <RiskBadge :level="exception.criticality" />
              <span class="badge badge-env">{{ exception.environment?.toUpperCase() }}</span>
            </div>
          </div>
          <h1 class="detail-title">{{ exception.title }}</h1>
          <div class="detail-meta-row">
            <span>Type: <strong>{{ formatType(exception.type) }}</strong></span>
            <span>Requester: <strong>{{ exception.requester?.name }}</strong></span>
            <span>Expires: <strong :class="expiryClass(exception.date_end)">{{ formatDate(exception.date_end) }}</strong></span>
            <span v-if="exception.vendor">Vendor: <strong>{{ exception.vendor.name }}</strong></span>
          </div>
        </div>

        <!-- Justification -->
        <div class="detail-card">
          <h2 class="section-title">Business Justification</h2>
          <p class="justification-text">{{ exception.business_justification }}</p>
          <div v-if="exception.technical_justification" class="mt-3">
            <h3 class="section-subtitle">Technical Justification</h3>
            <p class="justification-text">{{ exception.technical_justification }}</p>
          </div>
        </div>

        <!-- Risk Assessment -->
        <div class="detail-card" v-if="exception.risk_assessment">
          <h2 class="section-title">Risk Assessment</h2>
          <div class="risk-grid">
            <RiskScoreRow label="Privilege Type"    :score="exception.risk_assessment.privilege_type_score" :max="25" />
            <RiskScoreRow label="Environment"       :score="exception.risk_assessment.environment_score"    :max="25" />
            <RiskScoreRow label="Data Sensitivity"  :score="exception.risk_assessment.data_sensitivity_score" :max="25" />
            <RiskScoreRow label="Duration"          :score="exception.risk_assessment.duration_score"       :max="15" />
            <RiskScoreRow label="Vendor"            :score="exception.risk_assessment.vendor_score"         :max="10" />
          </div>
          <div class="risk-total-row">
            <span class="risk-total-label">Total Score</span>
            <span class="risk-total-value">{{ exception.risk_assessment.total_score }} / 100</span>
            <RiskBadge :level="exception.risk_assessment.risk_level" size="lg" />
          </div>
          <div v-if="exception.risk_assessment.manual_override" class="risk-override-notice">
            ⚠ Manual override applied by reviewer. Justification: {{ exception.risk_assessment.override_justification }}
          </div>
        </div>

        <!-- Compensating Controls -->
        <div class="detail-card" v-if="exception.compensating_controls?.length > 0">
          <h2 class="section-title">
            Compensating Controls
            <span :class="exception.compensating_controls_met ? 'badge-met' : 'badge-unmet'">
              {{ exception.compensating_controls_met ? 'Met' : 'Not Met' }}
            </span>
          </h2>
          <div class="control-list">
            <div v-for="ctrl in exception.compensating_controls" :key="ctrl.id" class="control-item">
              <div class="control-header">
                <span class="control-type badge">{{ ctrl.type }}</span>
                <span :class="controlStatusClass(ctrl.status)">{{ ctrl.status }}</span>
              </div>
              <p class="control-desc">{{ ctrl.description }}</p>
              <div v-if="ctrl.verified_at" class="control-verified">
                ✓ Verified {{ formatDate(ctrl.verified_at) }}
              </div>
            </div>
          </div>
        </div>

        <!-- Approval Steps -->
        <div class="detail-card">
          <h2 class="section-title">Approval Flow</h2>
          <div class="approval-flow">
            <div
              v-for="step in exception.approval_steps"
              :key="step.id"
              class="approval-step"
              :class="stepClass(step)"
            >
              <div class="step-number">{{ step.step_order }}</div>
              <div class="step-body">
                <div class="step-approver">{{ step.approver?.name ?? 'Pending assignment' }}</div>
                <div class="step-state">{{ formatStepState(step.state) }}</div>
                <div v-if="step.decided_at" class="step-decided">
                  {{ step.decided_by?.name }} · {{ formatDate(step.decided_at) }}
                </div>
                <div v-if="step.comment" class="step-comment">"{{ step.comment }}"</div>
                <!-- Decision actions for pending steps -->
                <div v-if="step.state === 'pending' && isMyStep(step)" class="step-actions">
                  <button @click="openApproveModal(step)" class="btn btn-xs btn-approve">✓ Approve</button>
                  <button @click="openRejectModal(step)" class="btn btn-xs btn-reject">✗ Reject</button>
                  <button @click="openDelegateModal(step)" class="btn btn-xs btn-ghost">→ Delegate</button>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Right: Audit Timeline -->
      <aside class="detail-sidebar">
        <div class="sidebar-card">
          <h2 class="section-title">Audit Timeline</h2>
          <div class="timeline">
            <div v-for="log in exception.audit_logs" :key="log.id" class="timeline-item">
              <div class="timeline-dot" :class="actionClass(log.action)"></div>
              <div class="timeline-content">
                <div class="timeline-action">{{ formatAction(log.action) }}</div>
                <div class="timeline-actor">{{ log.actor?.name ?? 'System' }}</div>
                <div class="timeline-time">{{ formatRelative(log.created_at) }}</div>
                <div v-if="log.new_value?.reason" class="timeline-detail">{{ log.new_value.reason }}</div>
              </div>
            </div>
          </div>
        </div>
      </aside>
    </div>

    <!-- Revoke modal -->
    <Modal :show="showRevokeModal" @close="showRevokeModal = false">
      <template #title>Revoke Exception</template>
      <form @submit.prevent="submitRevoke">
        <div class="form-group">
          <label class="form-label">Revocation Reason <span class="required">*</span></label>
          <textarea v-model="revokeForm.reason" rows="4" class="form-textarea" placeholder="Minimum 20 characters..." />
          <div v-if="revokeForm.errors.reason" class="field-error">{{ revokeForm.errors.reason }}</div>
        </div>
        <div class="modal-actions">
          <button type="button" @click="showRevokeModal = false" class="btn btn-ghost">Cancel</button>
          <button type="submit" class="btn btn-danger" :disabled="revokeForm.processing">
            {{ revokeForm.processing ? 'Revoking…' : 'Confirm Revocation' }}
          </button>
        </div>
      </form>
    </Modal>

    <!-- Close modal -->
    <Modal :show="showCloseModal" @close="showCloseModal = false">
      <template #title>Close Exception</template>
      <form @submit.prevent="submitClose">
        <div class="form-group">
          <label class="form-label">
            Closure Evidence
            <span v-if="requiresEvidence" class="required">*</span>
            <span v-else class="field-hint">(optional for Low/Medium risk)</span>
          </label>
          <textarea v-model="closeForm.closure_evidence" rows="4" class="form-textarea" placeholder="Describe how the exception has been remediated or is no longer needed..." />
          <div v-if="closeForm.errors.closure_evidence" class="field-error">{{ closeForm.errors.closure_evidence }}</div>
        </div>
        <div class="modal-actions">
          <button type="button" @click="showCloseModal = false" class="btn btn-ghost">Cancel</button>
          <button type="submit" class="btn btn-primary" :disabled="closeForm.processing">
            {{ closeForm.processing ? 'Closing…' : 'Confirm Closure' }}
          </button>
        </div>
      </form>
    </Modal>

    <!-- Step: Approve confirmation -->
    <Modal :show="showApproveModal" @close="showApproveModal = false">
      <template #title>✓ Approve Step</template>
      <form @submit.prevent="submitApprove">
        <div class="form-group">
          <label class="form-label">Comment <span class="field-hint">(optional)</span></label>
          <textarea v-model="stepDecideForm.comment" rows="3" class="form-textarea" placeholder="Any notes for the requester..." />
        </div>
        <div class="modal-actions">
          <button type="button" @click="showApproveModal = false" class="btn btn-ghost">Cancel</button>
          <button type="submit" class="btn btn-approve" :disabled="stepDecideForm.processing">✓ Confirm Approval</button>
        </div>
      </form>
    </Modal>

    <!-- Step: Reject modal -->
    <Modal :show="showRejectModal" @close="showRejectModal = false">
      <template #title>✗ Reject Step</template>
      <form @submit.prevent="submitReject">
        <div class="form-group">
          <label class="form-label">Rejection Reason <span class="required">*</span></label>
          <textarea v-model="stepDecideForm.comment" rows="4" class="form-textarea" placeholder="Explain why this exception cannot be approved..." required />
        </div>
        <div class="modal-actions">
          <button type="button" @click="showRejectModal = false" class="btn btn-ghost">Cancel</button>
          <button type="submit" class="btn btn-reject" :disabled="stepDecideForm.processing">✗ Confirm Rejection</button>
        </div>
      </form>
    </Modal>

    <!-- Step: Delegate modal -->
    <Modal :show="showDelegateModal" @close="showDelegateModal = false">
      <template #title>→ Delegate Step</template>
      <form @submit.prevent="submitDelegate">
        <div class="form-group">
          <label class="form-label">Delegate User ID <span class="required">*</span></label>
          <input v-model="delegateForm.delegate_to" type="text" class="form-input" placeholder="User UUID..." required />
          <div class="field-hint mt-1">Enter the UUID of the user to delegate to.</div>
        </div>
        <div class="form-group">
          <label class="form-label">Comment <span class="field-hint">(optional)</span></label>
          <textarea v-model="delegateForm.comment" rows="3" class="form-textarea" placeholder="Reason for delegation..." />
        </div>
        <div class="modal-actions">
          <button type="button" @click="showDelegateModal = false" class="btn btn-ghost">Cancel</button>
          <button type="submit" class="btn btn-primary" :disabled="delegateForm.processing">Delegate</button>
        </div>
      </form>
    </Modal>
  </AuthenticatedLayout>
</template>

<script setup>
import { ref, computed } from 'vue'
import { Link, usePage, useForm } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import StateBadge   from '@/Components/StateBadge.vue'
import RiskBadge    from '@/Components/RiskBadge.vue'
import RiskScoreRow from '@/Components/RiskScoreRow.vue'
import Modal        from '@/Components/Modal.vue'
import { formatDate, formatRelative, expiryClass } from '@/utils/dates.js'

const props = defineProps({ exception: { type: Object, required: true } })
const page  = usePage()

const currentUserId = computed(() => page.props.auth?.user?.id)
const userRole      = computed(() => page.props.auth?.user?.role)

// ── Submit for Approval ──────────────────────────────────────────────────────
const submitForm = useForm({})
const submitForApproval = () => {
  submitForm.post(route('exceptions.submit', props.exception.id))
}

// ── Revoke ───────────────────────────────────────────────────────────────────
const showRevokeModal = ref(false)
const revokeForm = useForm({ reason: '' })
const submitRevoke = () => {
  revokeForm.post(route('exceptions.revoke', props.exception.id), {
    onSuccess: () => { showRevokeModal.value = false }
  })
}

// ── Close ────────────────────────────────────────────────────────────────────
const showCloseModal = ref(false)
const closeForm = useForm({ closure_evidence: '' })
const requiresEvidence = computed(() => ['high', 'critical'].includes(props.exception.criticality))
const submitClose = () => {
  closeForm.post(route('exceptions.close', props.exception.id), {
    onSuccess: () => { showCloseModal.value = false }
  })
}

// ── Step Approve/Reject ──────────────────────────────────────────────────────
const showApproveModal = ref(false)
const showRejectModal  = ref(false)
const activeStep       = ref(null)
const stepDecideForm   = useForm({ decision: '', comment: '' })

const openApproveModal = (step) => {
  activeStep.value = step
  stepDecideForm.comment = ''
  stepDecideForm.decision = 'approve'
  showApproveModal.value = true
}
const openRejectModal = (step) => {
  activeStep.value = step
  stepDecideForm.comment = ''
  stepDecideForm.decision = 'reject'
  showRejectModal.value = true
}
const submitApprove = () => {
  stepDecideForm.post(route('approvals.decide', activeStep.value.id), {
    onSuccess: () => { showApproveModal.value = false }
  })
}
const submitReject = () => {
  if (!stepDecideForm.comment) return
  stepDecideForm.post(route('approvals.decide', activeStep.value.id), {
    onSuccess: () => { showRejectModal.value = false }
  })
}

// ── Delegate ─────────────────────────────────────────────────────────────────
const showDelegateModal = ref(false)
const delegateForm = useForm({ delegate_to: '', comment: '' })
const openDelegateModal = (step) => {
  activeStep.value = step
  delegateForm.reset()
  showDelegateModal.value = true
}
const submitDelegate = () => {
  delegateForm.post(route('approvals.delegate', activeStep.value.id), {
    onSuccess: () => { showDelegateModal.value = false }
  })
}

// ── Permission checks ────────────────────────────────────────────────────────
const canRevoke = computed(() => {
  const revokableStates = ['approved', 'expiring_soon', 'awaiting_approval']
  return revokableStates.includes(props.exception.state)
      && ['security_reviewer', 'tenant_admin'].includes(userRole.value)
})

const isMyStep = (step) => step.approver_id === currentUserId.value

// ── Formatters ───────────────────────────────────────────────────────────────
const formatType = (type) => ({
  access_elevation: 'Access Elevation',
  mfa_exception:    'MFA Exception',
  vendor_access:    'Vendor Access',
  break_glass:      'Break-Glass',
  sod_exception:    'SoD Exception',
  shadow_it:        'Shadow IT',
  legacy_system:    'Legacy System',
}[type] ?? type)

const stepClass = (step) => ({
  'step-approved': step.state === 'approved',
  'step-rejected': step.state === 'rejected',
  'step-pending':  step.state === 'pending',
  'step-delegated': step.state === 'delegated',
})

const formatStepState = (state) => ({
  pending:   'Pending Decision',
  approved:  '✓ Approved',
  rejected:  '✗ Rejected',
  delegated: '→ Delegated',
  expired:   '⏱ Timed Out',
  skipped:   '— Skipped',
}[state] ?? state)

const actionClass = (action) => ({
  'dot-create':   ['created'].includes(action),
  'dot-approve':  ['approval_decision'].includes(action),
  'dot-warning':  ['break_glass_activated', 'escalated'].includes(action),
  'dot-danger':   ['revoked'].includes(action),
  'dot-success':  ['closed'].includes(action),
  'dot-default':  true,
})

const formatAction = (action) => action.replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase())
const controlStatusClass = (s) => ({ planned: 'status-planned', active: 'status-active', verified: 'status-verified' }[s] ?? '')
</script>
