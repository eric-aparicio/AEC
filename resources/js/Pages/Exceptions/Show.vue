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
        <Link v-if="can.update" :href="route('exceptions.edit', exception.id)" class="btn btn-secondary">Edit draft</Link>
        <button v-if="can.delete" @click="deleteDraft" class="btn btn-ghost">Delete draft</button>
        <button
          v-if="can.submit"
          @click="submitForApproval"
          class="btn btn-primary"
          :disabled="submitForm.processing"
        >
          {{ submitForm.processing ? 'Submitting…' : (exception.is_break_glass ? '⚡ Activate Break-Glass' : 'Submit for Approval') }}
        </button>
        <button
          v-if="can.requestExtension"
          @click="showExtensionModal = true"
          class="btn btn-secondary"
        >Request Extension</button>
        <button
          v-if="canRevoke"
          @click="showRevokeModal = true"
          class="btn btn-danger"
        >Revoke</button>
        <button
          v-if="can.close"
          @click="showCloseModal = true"
          class="btn btn-secondary"
        >Close Exception</button>
        <button
          v-if="can.archive"
          @click="archiveException"
          class="btn btn-ghost"
          :disabled="archiveForm.processing"
        >Archive</button>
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
            <span v-if="exception.anonymized_at">Anonymized: <strong>{{ formatDate(exception.anonymized_at) }}</strong></span>
          </div>
          <div v-if="exception.tags?.length" class="tag-row">
            <Link
              v-for="tag in exception.tags"
              :key="tag"
              :href="route('exceptions.index', { tag })"
              class="tag-chip"
            >#{{ tag }}</Link>
          </div>
        </div>

        <!-- Periodic access review -->
        <div
          class="detail-card"
          :class="{ 'review-due-card': periodicReviewDue }"
          v-if="periodicReviewDue || exception.last_periodic_review_at"
        >
          <h2 class="section-title">
            Periodic Review
            <span v-if="periodicReviewDue" class="review-due-pill">Due</span>
          </h2>
          <p class="text-muted-sm">
            <template v-if="exception.last_periodic_review_at">
              Last reviewed {{ formatRelative(exception.last_periodic_review_at) }}
              <template v-if="exception.last_periodic_reviewer"> by {{ exception.last_periodic_reviewer.name }}</template>.
            </template>
            <template v-else>Not reviewed since approval.</template>
            <template v-if="periodicReviewDue"> This exception must be re-certified: confirm it is still needed and its controls are effective, or revoke it.</template>
          </p>
          <form v-if="can.periodicReview && periodicReviewDue" @submit.prevent="submitPeriodicReview" class="mt-3">
            <div class="form-group">
              <label class="form-label">Review notes <span class="required">*</span></label>
              <textarea v-model="periodicForm.notes" rows="2" class="form-textarea" placeholder="Still required because… controls checked…" />
              <div v-if="periodicForm.errors.notes" class="field-error">{{ periodicForm.errors.notes }}</div>
            </div>
            <button type="submit" class="btn btn-secondary btn-sm" :disabled="periodicForm.processing">
              {{ periodicForm.processing ? 'Saving…' : 'Confirm still required' }}
            </button>
          </form>
        </div>

        <!-- Break-glass post-hoc review -->
        <div class="detail-card" v-if="exception.is_break_glass && exception.approved_at">
          <h2 class="section-title">
            Break-Glass Review
            <span :class="exception.break_glass_reviewed_at ? 'badge-met' : 'badge-unmet'">
              {{ exception.break_glass_reviewed_at ? 'Reviewed' : 'Pending review (24h SLA)' }}
            </span>
          </h2>
          <p v-if="exception.break_glass_reviewed_at" class="justification-text">
            Reviewed {{ formatDate(exception.break_glass_reviewed_at) }}.
            <strong v-if="exception.break_glass_incident_flag">Flagged as a security incident.</strong>
            <span v-else>No incident flagged.</span>
          </p>
          <form v-else-if="can.reviewBreakGlass" @submit.prevent="submitBreakGlassReview">
            <div class="form-group">
              <label class="form-label">Review notes <span class="required">*</span></label>
              <textarea v-model="breakGlassForm.notes" rows="3" class="form-textarea" placeholder="What was done with the emergency access and was it justified?" />
              <div v-if="breakGlassForm.errors.notes" class="field-error">{{ breakGlassForm.errors.notes }}</div>
            </div>
            <label class="form-label"><input type="checkbox" v-model="breakGlassForm.incident" /> Flag as security incident</label>
            <div class="modal-actions">
              <button type="submit" class="btn btn-primary" :disabled="breakGlassForm.processing">Record Review</button>
            </div>
          </form>
          <p v-else class="field-hint">Awaiting review by a Security Reviewer.</p>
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
          <div v-if="exception.risk_score_manual_override !== null" class="risk-override-notice">
            ⚠ Score manually adjusted to <strong>{{ exception.risk_score_manual_override }}</strong> (calculated: {{ exception.risk_assessment.total_score }}).
            Justification: {{ exception.risk_override_reason }}
          </div>
          <button v-if="can.overrideRisk" @click="openOverride" class="btn btn-ghost btn-sm mt-2">Adjust risk score</button>
        </div>

        <!-- Compensating Controls -->
        <div class="detail-card" v-if="exception.compensating_controls?.length > 0 || exception.compensating_controls_required || can.addControl">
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
                ✓ Verified {{ formatDate(ctrl.verified_at) }}<span v-if="ctrl.verified_by"> by {{ ctrl.verified_by.name }}</span>
              </div>
              <button
                v-else-if="can.verifyControls"
                @click="verifyControl(ctrl)"
                class="btn btn-xs btn-approve mt-2"
              >✓ Verify control</button>
            </div>
            <p v-if="!exception.compensating_controls?.length" class="field-hint">
              No compensating controls proposed yet.
              <strong v-if="exception.compensating_controls_required">At least one is required for this risk level.</strong>
            </p>
          </div>
          <form v-if="can.addControl" @submit.prevent="submitControl" class="mt-3">
            <div class="control-form-row">
              <select v-model="controlForm.type" class="form-select sm" required>
                <option value="" disabled>Control type…</option>
                <option v-for="t in controlTypes" :key="t" :value="t">{{ t.replace(/_/g, ' ') }}</option>
              </select>
              <input v-model="controlForm.description" class="form-input" placeholder="Describe the control (min. 10 characters)" required />
              <button type="submit" class="btn btn-secondary btn-sm" :disabled="controlForm.processing">Add</button>
            </div>
            <div v-if="controlForm.errors.description || controlForm.errors.type" class="field-error">
              {{ controlForm.errors.description || controlForm.errors.type }}
            </div>
          </form>
        </div>

        <!-- Extensions -->
        <div class="detail-card" v-if="exception.extension_requests?.length > 0">
          <h2 class="section-title">Extension Requests</h2>
          <div class="control-list">
            <div v-for="ext in exception.extension_requests" :key="ext.id" class="control-item">
              <div class="control-header">
                <span>New end date: <strong>{{ formatDate(ext.new_date_end) }}</strong></span>
                <span :class="controlStatusClass(ext.state === 'approved' ? 'verified' : ext.state === 'pending' ? 'planned' : 'active')">{{ ext.state }}</span>
              </div>
              <p class="control-desc">{{ ext.reason }}</p>
              <p class="field-hint">
                Requested by {{ ext.requested_by?.name }}
                <span v-if="ext.is_reapproval_required"> · Extension limit exceeded: Security re-approval required</span>
              </p>
              <div v-if="ext.state === 'pending' && can.decideExtension" class="step-actions">
                <button @click="decideExtension(ext, 'approve')" class="btn btn-xs btn-approve">✓ Approve</button>
                <button @click="openExtensionReject(ext)" class="btn btn-xs btn-reject">✗ Reject</button>
              </div>
            </div>
          </div>
        </div>

        <!-- Approval Steps -->
        <div class="detail-card">
          <h2 class="section-title">Approval Flow</h2>
          <div class="approval-flow">
            <p v-if="!exception.approval_steps?.length" class="field-hint">
              {{ exception.state === 'draft' ? 'Approval steps are generated when the request is submitted.' : 'No approval steps.' }}
            </p>
            <div
              v-for="step in exception.approval_steps"
              :key="step.id"
              class="approval-step"
              :class="stepClass(step)"
            >
              <div class="step-number">{{ step.step_order }}</div>
              <div class="step-body">
                <div class="step-approver">{{ step.approver?.name ?? (step.group_id ? 'Any ' + step.group_id.replace(/_/g, ' ') : 'Pending assignment') }}</div>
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

        <!-- Attachments / evidence -->
        <div class="detail-card" v-if="exception.attachments?.length > 0 || can.attach">
          <h2 class="section-title">Evidence & Attachments</h2>
          <div class="control-list">
            <div v-for="file in exception.attachments" :key="file.id" class="control-item">
              <div class="control-header">
                <a :href="route('exceptions.attachments.show', [exception.id, file.id])" class="mono">📎 {{ file.filename }}</a>
                <span>
                  <span class="badge badge-env">{{ file.purpose.replace(/_/g, ' ') }}</span>
                  <span v-if="file.is_private" class="badge-unmet ml-2">private</span>
                </span>
              </div>
              <p class="field-hint">{{ formatSize(file.size_bytes) }} · {{ file.uploader?.name }} · {{ formatDate(file.created_at) }}</p>
            </div>
            <p v-if="!exception.attachments?.length" class="field-hint">No files attached yet.</p>
          </div>
          <form v-if="can.attach" @submit.prevent="submitAttachment" class="mt-3">
            <div class="control-form-row">
              <input type="file" class="form-input" @input="attachForm.file = $event.target.files[0]" required />
              <select v-model="attachForm.purpose" class="form-select sm">
                <option value="evidence">Evidence</option>
                <option value="justification">Justification</option>
                <option value="closure">Closure</option>
                <option value="control_proof">Control proof</option>
              </select>
              <select v-if="attachForm.purpose === 'control_proof' && exception.compensating_controls?.length" v-model="attachForm.control_id" class="form-select sm">
                <option :value="null">Control…</option>
                <option v-for="c in exception.compensating_controls" :key="c.id" :value="c.id">{{ c.type.replace(/_/g, ' ') }}</option>
              </select>
              <label class="field-hint"><input type="checkbox" v-model="attachForm.is_private" /> private</label>
              <button type="submit" class="btn btn-secondary btn-sm" :disabled="attachForm.processing || !attachForm.file">Upload</button>
            </div>
            <div class="field-hint">PDF, images, Office, CSV/TXT, ZIP · max 10 MB</div>
            <div v-if="attachForm.errors.file" class="field-error">{{ attachForm.errors.file }}</div>
          </form>
        </div>
      </div>

      <!-- Right: Audit Timeline -->
      <aside class="detail-sidebar">
        <div class="sidebar-card" v-if="watchers.length || can.manageWatchers">
          <h2 class="section-title">Watchers</h2>
          <p v-if="!watchers.length" class="text-muted-sm" style="margin-bottom:10px">Nobody else is notified about this exception.</p>
          <div class="watcher-list">
            <div v-for="w in watchers" :key="w.id" class="watcher-item">
              <span>{{ w.name }}<span class="watcher-role">{{ w.role.replace(/_/g, ' ') }}</span></span>
              <button
                v-if="can.manageWatchers"
                class="tag-remove"
                :aria-label="`Remove ${w.name}`"
                @click="saveWatchers(watchers.map(x => x.id).filter(id => id !== w.id))"
              >×</button>
            </div>
          </div>
          <div v-if="can.manageWatchers && availableWatchers.length" class="watcher-add">
            <select v-model="newWatcher" class="form-select">
              <option value="">Add a watcher…</option>
              <option v-for="u in availableWatchers" :key="u.id" :value="u.id">{{ u.name }}</option>
            </select>
            <button class="btn btn-secondary btn-sm" :disabled="!newWatcher || watcherForm.processing" @click="saveWatchers([...watchers.map(x => x.id), newWatcher])">Add</button>
          </div>
          <div v-if="watcherForm.errors.watchers" class="field-error">{{ watcherForm.errors.watchers }}</div>
        </div>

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
          <label class="form-label">Delegate to <span class="required">*</span></label>
          <select v-model="delegateForm.delegate_to" class="form-select" required>
            <option value="" disabled>Select an approver…</option>
            <option v-for="d in delegates" :key="d.id" :value="d.id">{{ d.name }} ({{ d.role.replace(/_/g, ' ') }})</option>
          </select>
          <div v-if="delegateForm.errors.delegate_to" class="field-error">{{ delegateForm.errors.delegate_to }}</div>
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
    <!-- Risk override modal -->
    <Modal :show="showOverrideModal" @close="showOverrideModal = false">
      <template #title>Adjust Risk Score</template>
      <form @submit.prevent="submitOverride">
        <div class="form-group">
          <label class="form-label">New score (0-100) <span class="required">*</span></label>
          <input v-model.number="overrideForm.score" type="number" min="0" max="100" class="form-input" required />
          <div class="field-hint">0-25 low · 26-50 medium · 51-75 high · 76-100 critical. A different level re-evaluates the approval flow.</div>
          <div v-if="overrideForm.errors.score" class="field-error">{{ overrideForm.errors.score }}</div>
        </div>
        <div class="form-group">
          <label class="form-label">Justification <span class="required">*</span></label>
          <textarea v-model="overrideForm.justification" rows="3" class="form-textarea" placeholder="Minimum 20 characters..." />
          <div v-if="overrideForm.errors.justification" class="field-error">{{ overrideForm.errors.justification }}</div>
        </div>
        <div class="modal-actions">
          <button type="button" @click="showOverrideModal = false" class="btn btn-ghost">Cancel</button>
          <button type="submit" class="btn btn-primary" :disabled="overrideForm.processing">Apply</button>
        </div>
      </form>
    </Modal>

    <!-- Extension request modal -->
    <Modal :show="showExtensionModal" @close="showExtensionModal = false">
      <template #title>Request Extension</template>
      <form @submit.prevent="submitExtension">
        <div class="form-group">
          <label class="form-label">New end date <span class="required">*</span></label>
          <input v-model="extensionForm.new_date_end" type="date" class="form-input" required />
          <div v-if="extensionForm.errors.new_date_end" class="field-error">{{ extensionForm.errors.new_date_end }}</div>
        </div>
        <div class="form-group">
          <label class="form-label">Reason <span class="required">*</span></label>
          <textarea v-model="extensionForm.reason" rows="3" class="form-textarea" placeholder="Minimum 20 characters..." />
          <div v-if="extensionForm.errors.reason" class="field-error">{{ extensionForm.errors.reason }}</div>
        </div>
        <div class="form-group">
          <label class="form-label">Risk change justification <span class="field-hint">(optional)</span></label>
          <textarea v-model="extensionForm.risk_delta_justification" rows="2" class="form-textarea" />
        </div>
        <div class="modal-actions">
          <button type="button" @click="showExtensionModal = false" class="btn btn-ghost">Cancel</button>
          <button type="submit" class="btn btn-primary" :disabled="extensionForm.processing">Request</button>
        </div>
      </form>
    </Modal>

    <!-- Extension reject modal -->
    <Modal :show="showExtensionRejectModal" @close="showExtensionRejectModal = false">
      <template #title>✗ Reject Extension</template>
      <form @submit.prevent="decideExtension(activeExtension, 'reject')">
        <div class="form-group">
          <label class="form-label">Reason <span class="required">*</span></label>
          <textarea v-model="extensionDecideForm.comment" rows="3" class="form-textarea" required />
          <div v-if="extensionDecideForm.errors.comment" class="field-error">{{ extensionDecideForm.errors.comment }}</div>
        </div>
        <div class="modal-actions">
          <button type="button" @click="showExtensionRejectModal = false" class="btn btn-ghost">Cancel</button>
          <button type="submit" class="btn btn-reject" :disabled="extensionDecideForm.processing">✗ Confirm Rejection</button>
        </div>
      </form>
    </Modal>
  </AuthenticatedLayout>
</template>

<script setup>
import { ref, computed } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import StateBadge   from '@/Components/StateBadge.vue'
import RiskBadge    from '@/Components/RiskBadge.vue'
import RiskScoreRow from '@/Components/RiskScoreRow.vue'
import Modal        from '@/Components/Modal.vue'
import { formatDate, formatRelative, expiryClass } from '@/utils/dates.js'

const props = defineProps({
  exception:    { type: Object, required: true },
  can:          { type: Object, default: () => ({}) },
  delegates:    { type: Array,  default: () => [] },
  controlTypes: { type: Array,  default: () => [] },
  watchers:          { type: Array,   default: () => [] },
  watcherOptions:    { type: Array,   default: () => [] },
  periodicReviewDue: { type: Boolean, default: false },
})

// ── Watchers ─────────────────────────────────────────────────────────────────
const newWatcher  = ref('')
const watcherForm = useForm({ watchers: [] })
const availableWatchers = computed(() =>
  props.watcherOptions.filter(u => !props.watchers.some(w => w.id === u.id))
)
const saveWatchers = (ids) => {
  watcherForm.watchers = ids
  watcherForm.put(route('exceptions.watchers.update', props.exception.id), {
    preserveScroll: true,
    onSuccess: () => { newWatcher.value = '' },
  })
}

// ── Archive ──────────────────────────────────────────────────────────────────
const archiveForm = useForm({})
const archiveException = () => {
  if (!confirm('Archive this exception? It will be hidden from the default list.')) return
  archiveForm.post(route('exceptions.archive', props.exception.id))
}

// ── Periodic review ──────────────────────────────────────────────────────────
const periodicForm = useForm({ notes: '' })
const submitPeriodicReview = () => {
  periodicForm.post(route('exceptions.periodic-review', props.exception.id), {
    preserveScroll: true,
    onSuccess: () => periodicForm.reset(),
  })
}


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
const canRevoke = computed(() => !!props.can.revoke)
const isMyStep  = (step) => (props.can.decideStepIds ?? []).includes(step.id)

// ── Draft edit/delete ───────────────────────────────────────────────────────
const deleteDraft = () => {
  if (confirm(`Delete draft ${props.exception.human_readable_id}?`)) {
    router.delete(route('exceptions.destroy', props.exception.id))
  }
}

// ── Risk override ───────────────────────────────────────────────────────────
const showOverrideModal = ref(false)
const overrideForm = useForm({ score: 0, justification: '' })
const openOverride = () => {
  overrideForm.score = props.exception.risk_score_manual_override ?? props.exception.risk_score
  overrideForm.justification = ''
  overrideForm.clearErrors()
  showOverrideModal.value = true
}
const submitOverride = () => {
  overrideForm.post(route('exceptions.risk-override', props.exception.id), {
    preserveScroll: true,
    onSuccess: () => { showOverrideModal.value = false },
  })
}

// ── Attachments ─────────────────────────────────────────────────────────────
const attachForm = useForm({ file: null, purpose: 'evidence', is_private: false, control_id: null })
const submitAttachment = () => {
  attachForm.post(route('exceptions.attachments.store', props.exception.id), {
    forceFormData: true,
    preserveScroll: true,
    onSuccess: () => attachForm.reset(),
  })
}
const formatSize = (b) => b > 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB'

// ── Compensating controls ───────────────────────────────────────────────────
const controlForm = useForm({ type: '', description: '' })
const submitControl = () => {
  controlForm.post(route('exceptions.controls.store', props.exception.id), {
    preserveScroll: true,
    onSuccess: () => controlForm.reset(),
  })
}
const verifyControl = (ctrl) => {
  router.post(route('exceptions.controls.verify', [props.exception.id, ctrl.id]), {}, { preserveScroll: true })
}

// ── Break-glass review ──────────────────────────────────────────────────────
const breakGlassForm = useForm({ incident: false, notes: '' })
const submitBreakGlassReview = () => {
  breakGlassForm.post(route('exceptions.break-glass-review', props.exception.id), { preserveScroll: true })
}

// ── Extensions ──────────────────────────────────────────────────────────────
const showExtensionModal = ref(false)
const extensionForm = useForm({ new_date_end: '', reason: '', risk_delta_justification: '' })
const submitExtension = () => {
  extensionForm.post(route('exceptions.extensions.store', props.exception.id), {
    onSuccess: () => { showExtensionModal.value = false; extensionForm.reset() },
  })
}
const showExtensionRejectModal = ref(false)
const activeExtension = ref(null)
const extensionDecideForm = useForm({ decision: '', comment: '' })
const openExtensionReject = (ext) => {
  activeExtension.value = ext
  extensionDecideForm.comment = ''
  showExtensionRejectModal.value = true
}
const decideExtension = (ext, decision) => {
  extensionDecideForm.decision = decision
  if (decision === 'approve') extensionDecideForm.comment = ''
  extensionDecideForm.post(route('exceptions.extensions.decide', [props.exception.id, ext.id]), {
    preserveScroll: true,
    onSuccess: () => { showExtensionRejectModal.value = false },
  })
}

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
  'dot-create':   ['created', 'updated', 'attachment_added', 'control_added', 'watchers_updated'].includes(action),
  'dot-approve':  ['approval_decision', 'control_verified', 'extension_approved', 'break_glass_reviewed', 'periodic_review'].includes(action),
  'dot-warning':  ['break_glass_activated', 'escalated', 'risk_overridden', 'break_glass_review_overdue', 'periodic_review_due'].includes(action),
  'dot-danger':   ['revoked', 'extension_rejected', 'anonymized'].includes(action),
  'dot-success':  ['closed', 'archived'].includes(action),
  'dot-default':  true,
})

const formatAction = (action) => action.replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase())
const controlStatusClass = (s) => ({ planned: 'status-planned', active: 'status-active', verified: 'status-verified' }[s] ?? '')
</script>
