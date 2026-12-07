<template>
  <AuthenticatedLayout>
    <template #header>
      <h1 class="page-title">{{ t('Approvals inbox') }}</h1>
      <div class="topbar-actions">
        <span class="text-muted text-sm">{{ t(':count pending', { count: pendingSteps.length }) }}</span>
      </div>
    </template>

    <!-- Empty state -->
    <div v-if="pendingSteps.length === 0" class="empty-inbox">
      <div class="empty-inbox-icon">✓</div>
      <h2 class="empty-inbox-title">{{ t('All caught up!') }}</h2>
      <p class="empty-inbox-desc">{{ t('You have no pending approval requests at this time.') }}</p>
      <Link :href="route('exceptions.index')" class="btn btn-secondary mt-3">{{ t('Browse exceptions') }}</Link>
    </div>

    <!-- Approval cards -->
    <div v-else class="approval-inbox">
      <div
        v-for="step in pendingSteps"
        :key="step.id"
        class="approval-card"
      >
        <div class="approval-card-header">
          <div class="approval-card-id">
            <span class="mono text-xs">{{ step.exception_request?.human_readable_id }}</span>
            <span v-if="step.exception_request?.is_break_glass" class="badge-glass ml-2">⚡ {{ t('BREAK-GLASS') }}</span>
          </div>
          <div class="approval-card-badges">
            <RiskBadge :level="step.exception_request?.criticality" />
            <span class="badge badge-env">{{ step.exception_request?.environment?.toUpperCase() }}</span>
          </div>
        </div>

        <h3 class="approval-card-title">{{ step.exception_request?.title }}</h3>

        <div class="approval-card-meta">
          <span>{{ t('Requested by') }} <strong>{{ step.exception_request?.requester?.name }}</strong></span>
          <span>{{ t('Expires') }} <strong :class="expiryClass(step.exception_request?.date_end)">{{ formatDate(step.exception_request?.date_end) }}</strong></span>
          <span>{{ t('Step') }} <strong>{{ step.step_order }}</strong></span>
          <span v-if="step.timeout_hours">{{ t('Timeout in') }} <strong>{{ t(':hoursh', { hours: step.timeout_hours }) }}</strong></span>
        </div>

        <!-- Justification preview -->
        <div class="approval-card-justification">
          {{ truncate(step.exception_request?.business_justification, 200) }}
        </div>

        <!-- Action buttons -->
        <div class="approval-card-actions">
          <Link :href="route('exceptions.show', step.exception_request_id)" class="btn btn-secondary btn-sm">
            {{ t('View details') }}
          </Link>
          <button
            @click="openDecideModal(step, 'approve')"
            class="btn btn-approve btn-sm"
          >✓ {{ t('Approve') }}</button>
          <button
            @click="openDecideModal(step, 'reject')"
            class="btn btn-reject btn-sm"
          >✗ {{ t('Reject') }}</button>
          <button
            @click="openDelegateModal(step)"
            class="btn btn-ghost btn-sm"
          >→ {{ t('Delegate') }}</button>
        </div>
      </div>
    </div>

    <!-- Approve/Reject Decision Modal -->
    <Modal :show="showDecideModal" @close="showDecideModal = false">
      <template #title>
        {{ decideAction === 'approve' ? '✓ ' + t('Approve exception') : '✗ ' + t('Reject exception') }}
      </template>
      <form @submit.prevent="submitDecision">
        <div class="form-group">
          <label class="form-label">
            {{ t('Comment') }}
            <span v-if="decideAction === 'reject'" class="required">*</span>
            <span v-else class="field-hint">{{ t('(optional)') }}</span>
          </label>
          <textarea
            v-model="decideForm.comment"
            rows="4"
            :required="decideAction === 'reject'"
            class="form-textarea"
            :placeholder="decideAction === 'approve'
              ? t('Any notes for the requester...')
              : t('Explain why this exception cannot be approved (required for rejections)')"
          />
          <div v-if="decideForm.errors.comment" class="field-error">{{ decideForm.errors.comment }}</div>
        </div>
        <div class="modal-actions">
          <button type="button" @click="showDecideModal = false" class="btn btn-ghost">{{ t('Cancel') }}</button>
          <button
            type="submit"
            :class="decideAction === 'approve' ? 'btn btn-approve' : 'btn btn-reject'"
            :disabled="decideForm.processing"
          >
            {{ decideAction === 'approve' ? '✓ ' + t('Confirm approval') : '✗ ' + t('Confirm rejection') }}
          </button>
        </div>
      </form>
    </Modal>

    <!-- Delegate Modal -->
    <Modal :show="showDelegateModal" @close="showDelegateModal = false">
      <template #title>→ {{ t('Delegate step') }}</template>
      <form @submit.prevent="submitDelegate">
        <div class="form-group">
          <label class="form-label">{{ t('Delegate to') }} <span class="required">*</span></label>
          <input
            v-model="delegateForm.delegate_to_email"
            type="email"
            class="form-input"
            :placeholder="t('Enter the delegate\'s e-mail address...')"
          />
          <div class="field-hint mt-1">{{ t('The user must be registered in your organization.') }}</div>
          <div v-if="delegateForm.errors.delegate_to || delegateForm.errors.delegate_to_email" class="field-error">
            {{ delegateForm.errors.delegate_to || delegateForm.errors.delegate_to_email }}
          </div>
        </div>
        <div class="form-group">
          <label class="form-label">{{ t('Comment') }} <span class="field-hint">{{ t('(optional)') }}</span></label>
          <textarea v-model="delegateForm.comment" rows="3" class="form-textarea" :placeholder="t('Reason for delegation...')" />
        </div>
        <div class="modal-actions">
          <button type="button" @click="showDelegateModal = false" class="btn btn-ghost">{{ t('Cancel') }}</button>
          <button type="submit" class="btn btn-primary" :disabled="delegateForm.processing">{{ t('Delegate') }}</button>
        </div>
      </form>
    </Modal>
  </AuthenticatedLayout>
</template>

<script setup>
import { ref } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import RiskBadge from '@/Components/RiskBadge.vue'
import Modal from '@/Components/Modal.vue'
import { formatDate, expiryClass } from '@/utils/dates.js'
import { t } from '@/i18n.js'

const props = defineProps({
  pendingSteps: { type: Array, default: () => [] },
})

// --- Decision ---
const showDecideModal = ref(false)
const decideAction    = ref('approve')
const activeStep      = ref(null)

const decideForm = useForm({ decision: '', comment: '' })

const openDecideModal = (step, action) => {
  activeStep.value    = step
  decideAction.value  = action
  decideForm.comment  = ''
  decideForm.decision = action
  showDecideModal.value = true
}

const submitDecision = () => {
  if (!activeStep.value) return
  decideForm.post(route('approvals.decide', activeStep.value.id), {
    onSuccess: () => { showDecideModal.value = false },
  })
}

// --- Delegate ---
const showDelegateModal = ref(false)
const delegateForm = useForm({ delegate_to: '', delegate_to_email: '', comment: '' })

const openDelegateModal = (step) => {
  activeStep.value = step
  delegateForm.reset()
  showDelegateModal.value = true
}

const submitDelegate = () => {
  if (!activeStep.value) return
  delegateForm.post(route('approvals.delegate', activeStep.value.id), {
    onSuccess: () => { showDelegateModal.value = false },
  })
}

// --- Helpers ---
const truncate = (str, maxLen) => {
  if (!str) return ''
  return str.length > maxLen ? str.slice(0, maxLen) + '…' : str
}
</script>
