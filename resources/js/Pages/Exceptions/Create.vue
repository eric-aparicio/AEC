<template>
  <AuthenticatedLayout>
    <template #header>
      <div class="breadcrumb">
        <Link :href="route('exceptions.index')">{{ t('Exceptions') }}</Link>
        <span class="breadcrumb-sep">/</span>
        <span>{{ isEdit ? t('Edit draft :id', { id: exception.human_readable_id }) : t('New Exception Request') }}</span>
      </div>
    </template>

    <div class="wizard-container">
      <!-- Step progress indicator -->
      <div class="wizard-steps">
        <div
          v-for="(label, idx) in stepLabels"
          :key="idx"
          class="wizard-step-indicator"
          :class="{
            'step-active':    currentStep === idx,
            'step-completed': currentStep > idx,
            'step-pending':   currentStep < idx,
          }"
        >
          <div class="step-dot">{{ currentStep > idx ? '✓' : idx + 1 }}</div>
          <span class="step-label">{{ label }}</span>
        </div>
      </div>

      <form @submit.prevent="handleSubmit" class="wizard-form">
        <!-- ---------------------------------------------------------------- -->
        <!-- STEP 0: Type & Asset                                             -->
        <!-- ---------------------------------------------------------------- -->
        <div v-if="currentStep === 0" class="wizard-panel">
          <h2 class="wizard-panel-title">{{ t('Exception Type & Target Asset') }}</h2>
          <div class="form-group">
            <label class="form-label">{{ t('Exception Type') }} <span class="required">*</span></label>
            <div class="type-grid">
              <button
                v-for="(label, key) in types"
                :key="key"
                type="button"
                class="type-card"
                :class="{ 'type-card-selected': form.type === key, 'type-card-glass': key === 'break_glass' }"
                @click="form.type = key"
              >
                <span class="type-icon">{{ typeIcon(key) }}</span>
                <span class="type-label">{{ label }}</span>
                <span v-if="key === 'break_glass'" class="type-warning">{{ t('Immediate auto-approval · Post-hoc review required within 24h') }}</span>
              </button>
            </div>
            <div v-if="errors.type" class="field-error">{{ errors.type }}</div>
          </div>

          <div class="form-group" v-if="form.type">
            <label class="form-label">{{ t('Target Asset') }}</label>
            <select v-model="form.asset_target_id" class="form-select">
              <option value="">{{ t('Select asset (optional)') }}</option>
              <option v-for="asset in assets" :key="asset.id" :value="asset.id">
                {{ asset.name }} ({{ asset.type }} · {{ asset.environment }})
              </option>
            </select>
          </div>

          <div class="form-group" v-if="form.type === 'vendor_access'">
            <label class="form-label">{{ t('Vendor') }} <span class="required">*</span></label>
            <select v-model="form.vendor_id" class="form-select">
              <option value="">{{ t('Select vendor...') }}</option>
              <option v-for="vendor in vendors" :key="vendor.id" :value="vendor.id">{{ vendor.name }}</option>
            </select>
          </div>

          <!-- Break-glass warning banner -->
          <div v-if="form.type === 'break_glass'" class="warning-banner">
            <strong>⚡ {{ t('Break-Glass Activation') }}</strong>
            <p>{{ t('This exception will be auto-approved immediately. A Security Reviewer must review it within 24 hours. Negative review results in retroactive revocation with audit evidence.') }}</p>
          </div>
        </div>

        <!-- ---------------------------------------------------------------- -->
        <!-- STEP 1: Justification & Dates                                   -->
        <!-- ---------------------------------------------------------------- -->
        <div v-if="currentStep === 1" class="wizard-panel">
          <h2 class="wizard-panel-title">{{ t('Justification & Duration') }}</h2>
          <div class="form-group">
            <label class="form-label">{{ t('Title') }} <span class="required">*</span></label>
            <input v-model="form.title" type="text" class="form-input" :placeholder="t('Brief, descriptive title...')" maxlength="255" />
            <div v-if="errors.title" class="field-error">{{ errors.title }}</div>
          </div>

          <div class="form-group">
            <label class="form-label">
              {{ t('Business Justification') }} <span class="required">*</span>
              <span class="field-hint">{{ t('Minimum 50 characters. Explain the business need, not just the technical request.') }}</span>
            </label>
            <textarea v-model="form.business_justification" rows="5" class="form-textarea" :placeholder="t('Explain the business need and impact of not granting this exception...')" minlength="50"></textarea>
            <div class="char-count" :class="{ 'char-count-ok': form.business_justification.length >= 50 }">
              {{ t(':count / 50 min', { count: form.business_justification.length }) }}
            </div>
            <div v-if="errors.business_justification" class="field-error">{{ errors.business_justification }}</div>
          </div>

          <div class="form-group">
            <label class="form-label">{{ t('Technical Justification') }}</label>
            <textarea v-model="form.technical_justification" rows="3" class="form-textarea" :placeholder="t('Technical details, constraints, alternatives considered...')"></textarea>
          </div>

          <div class="form-row">
            <div class="form-group">
              <label class="form-label">{{ t('Start Date') }} <span class="required">*</span></label>
              <input v-model="form.date_start" type="date" class="form-input" :min="today" />
              <div v-if="errors.date_start" class="field-error">{{ errors.date_start }}</div>
            </div>
            <div class="form-group">
              <label class="form-label">{{ t('End Date') }} <span class="required">*</span>
                <span v-if="form.type === 'shadow_it'" class="field-hint text-warning">{{ t('Max 90 days for Shadow IT') }}</span>
              </label>
              <input v-model="form.date_end" type="date" class="form-input" :min="form.date_start || today" :max="maxDateEnd" />
              <div v-if="errors.date_end" class="field-error">{{ errors.date_end }}</div>
            </div>
          </div>

          <div class="form-group">
            <label class="form-label">{{ t('Environment') }} <span class="required">*</span></label>
            <div class="radio-group">
              <label v-for="(label, val) in envOptions" :key="val" class="radio-option" :class="{ 'radio-selected': form.environment === val }">
                <input type="radio" v-model="form.environment" :value="val" class="sr-only" />
                {{ label }}
              </label>
            </div>
          </div>

          <div class="form-group">
            <label class="form-label">{{ t('Tags') }} <span class="form-hint">{{ t('(optional, press Enter or comma to add)') }}</span></label>
            <div class="tag-input">
              <span v-for="(tag, i) in form.tags" :key="tag" class="tag-chip">
                {{ tag }}
                <button type="button" class="tag-remove" @click="form.tags.splice(i, 1)" :aria-label="t('Remove :tag', { tag })">×</button>
              </span>
              <input
                v-model="tagDraft"
                type="text"
                class="tag-input-field"
                maxlength="50"
                :placeholder="t('e.g. pci, sox, q3-audit')"
                @keydown="onTagKey"
                @blur="addTag"
              />
            </div>
            <div v-if="errors.tags" class="field-error">{{ errors.tags }}</div>
          </div>
        </div>

        <!-- ---------------------------------------------------------------- -->
        <!-- STEP 2: Risk & Mitigations                                       -->
        <!-- ---------------------------------------------------------------- -->
        <div v-if="currentStep === 2" class="wizard-panel">
          <h2 class="wizard-panel-title">{{ t('Risk & Compensating Controls') }}</h2>

          <div class="risk-preview-card">
            <div class="risk-preview-label">{{ t('Estimated Risk Score (calculated automatically on submission)') }}</div>
            <div class="risk-preview-factors">
              <div class="risk-factor">{{ t('Type') }}: <strong>{{ typeRiskScore }}/25</strong></div>
              <div class="risk-factor">{{ t('Environment') }}: <strong>{{ envRiskScore }}/25</strong></div>
              <div class="risk-factor">{{ t('Data') }}: <strong>{{ dataRiskScore }}/25</strong></div>
              <div class="risk-factor">{{ t('Duration') }}: <strong>{{ durationRiskScore }}/15</strong></div>
              <div class="risk-factor">{{ t('Vendor') }}: <strong>{{ form.vendor_id ? 10 : 0 }}/10</strong></div>
            </div>
            <div class="risk-preview-total">
              {{ t('Estimated total: ~:score / 100', { score: estimatedScore }) }} →
              <RiskBadge :level="estimatedLevel" />
            </div>
          </div>

          <div class="form-group" v-if="needsControls">
            <div class="controls-required-notice">
              ⚠ <template v-for="(part, i) in t('Risk level :level requires at least one verified compensating control before approval.').split(':level')" :key="i"><strong v-if="i">{{ t(levelLabels[estimatedLevel]).toUpperCase() }}</strong>{{ part }}</template>
            </div>
            <label class="form-label">{{ t('Compensating Controls') }}</label>
            <div v-for="(ctrl, idx) in form.compensating_controls" :key="idx" class="control-form-row">
              <select v-model="ctrl.type" class="form-select sm">
                <option value="">{{ t('Type...') }}</option>
                <option v-for="(label, val) in controlTypeOptions" :key="val" :value="val">{{ label }}</option>
              </select>
              <input v-model="ctrl.description" type="text" class="form-input" :placeholder="t('Describe the control...')" />
              <button type="button" @click="removeControl(idx)" class="btn btn-xs btn-ghost">✕</button>
            </div>
            <button type="button" @click="addControl" class="btn btn-ghost btn-sm">+ {{ t('Add Control') }}</button>
          </div>

          <div class="form-group">
            <label class="form-label">{{ t('Business Unit') }}</label>
            <select v-model="form.business_unit_id" class="form-select">
              <option value="">{{ t('Select business unit...') }}</option>
              <option v-for="bu in businessUnits" :key="bu.id" :value="bu.id">{{ bu.name }}</option>
            </select>
          </div>
        </div>

        <!-- ---------------------------------------------------------------- -->
        <!-- STEP 3: Review                                                   -->
        <!-- ---------------------------------------------------------------- -->
        <div v-if="currentStep === 3" class="wizard-panel">
          <h2 class="wizard-panel-title">{{ t('Review & Submit') }}</h2>

          <div class="review-grid">
            <div class="review-field">
              <span class="review-label">{{ t('Type') }}</span>
              <span class="review-value">{{ types[form.type] }}</span>
            </div>
            <div class="review-field">
              <span class="review-label">{{ t('Title') }}</span>
              <span class="review-value">{{ form.title }}</span>
            </div>
            <div class="review-field">
              <span class="review-label">{{ t('Environment') }}</span>
              <span class="review-value">{{ envOptions[form.environment] }}</span>
            </div>
            <div class="review-field" v-if="form.tags.length">
              <span class="review-label">{{ t('Tags') }}</span>
              <span class="review-value">{{ form.tags.join(', ') }}</span>
            </div>
            <div class="review-field">
              <span class="review-label">{{ t('Duration') }}</span>
              <span class="review-value">{{ form.date_start }} → {{ form.date_end }}</span>
            </div>
            <div class="review-field review-field-full">
              <span class="review-label">{{ t('Business Justification') }}</span>
              <span class="review-value">{{ form.business_justification }}</span>
            </div>
          </div>

          <div v-if="Object.keys(form.errors).length" class="field-error mt-4">
            <div v-for="(msg, key) in form.errors" :key="key">{{ msg }}</div>
          </div>

          <div v-if="form.type === 'break_glass'" class="warning-banner mt-4">
            <strong>⚡ {{ t('You are about to activate Break-Glass access.') }}</strong>
            <p>{{ t('This will be logged, flagged, and reviewed by Security within 24 hours. Misuse will result in retroactive revocation.') }}</p>
          </div>
        </div>

        <!-- Navigation -->
        <div class="wizard-nav">
          <button type="button" v-if="currentStep > 0" @click="currentStep--" class="btn btn-ghost">← {{ t('Back') }}</button>
          <div class="wizard-nav-right">
            <div v-if="stepError" class="field-error">{{ stepError }}</div>
            <button type="button" v-if="currentStep < stepLabels.length - 1" @click="nextStep" class="btn btn-primary">
              {{ t('Next') }} →
            </button>
            <button
              v-if="currentStep === stepLabels.length - 1"
              type="button"
              class="btn btn-secondary"
              :disabled="form.processing"
              @click="send(false)"
            >{{ t('Save as draft') }}</button>
            <button v-if="currentStep === stepLabels.length - 1" type="submit" class="btn btn-primary" :class="{ 'btn-glass': form.type === 'break_glass' }" :disabled="form.processing">
              {{ form.processing ? t('Submitting…') : (form.type === 'break_glass' ? '⚡ ' + t('Activate Break-Glass') : t('Submit Exception Request')) }}
            </button>
          </div>
        </div>
      </form>
    </div>
  </AuthenticatedLayout>
</template>

<script setup>
import { ref, computed } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import RiskBadge from '@/Components/RiskBadge.vue'
import { t } from '@/i18n.js'

const props = defineProps({
  assets:        { type: Array, default: () => [] },
  vendors:       { type: Array, default: () => [] },
  businessUnits: { type: Array, default: () => [] },
  types:         { type: Object, required: true },
  exception:     { type: Object, default: null }, // set when editing a draft
})

const currentStep = ref(0)
const stepLabels  = computed(() => [t('Type & Asset'), t('Justification & Dates'), t('Risk & Controls'), t('Review')])
const stepError   = ref('')

// Local date (toISOString() is UTC and can be "yesterday" around midnight)
const today = new Date().toLocaleDateString('en-CA')

const isEdit = computed(() => !!props.exception)
const existingControls = computed(() => props.exception?.controls ?? 0)

const form = useForm({
  type:                    props.exception?.type ?? '',
  title:                   props.exception?.title ?? '',
  business_justification:  props.exception?.business_justification ?? '',
  technical_justification: props.exception?.technical_justification ?? '',
  asset_target_id:         props.exception?.asset_target_id ?? '',
  vendor_id:               props.exception?.vendor_id ?? '',
  date_start:              props.exception?.date_start ?? today,
  date_end:                props.exception?.date_end ?? '',
  environment:             props.exception?.environment ?? 'prod',
  business_unit_id:        props.exception?.business_unit_id ?? '',
  tags:                    [...(props.exception?.tags ?? [])],
  compensating_controls:   [],
})

const tagDraft = ref('')
const onTagKey = (e) => {
  if (e.key === 'Enter' || e.key === ',') { e.preventDefault(); addTag() }
  else if (e.key === 'Backspace' && !tagDraft.value && form.tags.length) form.tags.pop()
}
const addTag = () => {
  const tag = tagDraft.value.trim().toLowerCase().replace(/,/g, '')
  if (tag && !form.tags.includes(tag) && form.tags.length < 10) form.tags.push(tag)
  tagDraft.value = ''
}

const errors = computed(() => form.errors)

const envOptions = computed(() => ({ prod: t('Production'), pre: t('Pre-production'), qa: t('QA'), dev: t('Development') }))

const controlTypeOptions = computed(() => ({
  monitoring:           t('Monitoring'),
  network_segmentation: t('Network Segmentation'),
  mfa_alternative:      t('MFA Alternative'),
  audit_logging:        t('Audit Logging'),
  access_restriction:   t('Access Restriction'),
  other:                t('Other'),
}))

const levelLabels = { low: 'Low', medium: 'Medium', high: 'High', critical: 'Critical' }

const maxDateEnd = computed(() => {
  if (form.type === 'shadow_it') {
    const d = new Date(form.date_start || today)
    d.setDate(d.getDate() + 90)
    return d.toISOString().split('T')[0]
  }
  return null
})

// Estimated risk scores
const typeScores = { break_glass: 25, access_elevation: 20, sod_exception: 20, vendor_access: 15, mfa_exception: 15, shadow_it: 10, legacy_system: 5 }
const typeRiskScore = computed(() => typeScores[form.type] ?? 5)
const envRiskScore  = computed(() => ({ prod: 25, pre: 15, qa: 5, dev: 0 }[form.environment] ?? 10))
const durationRiskScore = computed(() => {
  if (!form.date_start || !form.date_end) return 0
  const days = Math.ceil((new Date(form.date_end) - new Date(form.date_start)) / 86400000)
  return days > 90 ? 15 : days > 30 ? 10 : days > 7 ? 5 : 0
})
// Mirrors RiskScoringService::scoreDataSensitivity (unknown asset = 10)
const dataRiskScore = computed(() => {
  const asset = props.assets.find(a => a.id === form.asset_target_id)
  if (!asset) return 10
  return { phi: 25, financial: 25, pii: 20, confidential: 15, internal: 10, public: 0 }[asset.data_classification] ?? 10
})
const estimatedScore = computed(() => form.type === 'break_glass'
  ? 100
  : typeRiskScore.value + envRiskScore.value + dataRiskScore.value + durationRiskScore.value + (form.vendor_id ? 10 : 0))
const estimatedLevel  = computed(() => {
  const s = estimatedScore.value
  return s <= 25 ? 'low' : s <= 50 ? 'medium' : s <= 75 ? 'high' : 'critical'
})
// Break-glass is auto-approved and reviewed afterwards: no controls up front
const needsControls = computed(() => form.type !== 'break_glass' && ['high', 'critical'].includes(estimatedLevel.value))

const typeIcon = (type) => ({ access_elevation: '🔑', mfa_exception: '📵', vendor_access: '🏢', break_glass: '⚡', sod_exception: '⚖', shadow_it: '💡', legacy_system: '🖥' }[type] ?? '📋')

const addControl    = () => form.compensating_controls.push({ type: '', description: '' })
const removeControl = (idx) => form.compensating_controls.splice(idx, 1)

const nextStep = () => {
  if (validateStep()) currentStep.value++
}

const validateStep = () => {
  stepError.value = ''
  if (currentStep.value === 0 && !form.type) {
    stepError.value = t('Please select an exception type.')
    return false
  }
  if (currentStep.value === 0 && form.type === 'vendor_access' && !form.vendor_id) {
    stepError.value = t('Vendor access exceptions must specify the vendor.')
    return false
  }
  if (currentStep.value === 2 && needsControls.value) {
    const complete = form.compensating_controls.filter(c => c.type && c.description?.length >= 10)
    if (complete.length === 0 && existingControls.value === 0) {
      stepError.value = t('Add at least one compensating control (type + description of 10+ characters).')
      return false
    }
  }
  if (currentStep.value === 1) {
    if (!form.title || form.title.length < 5) {
      stepError.value = t('Title must be at least 5 characters.')
      return false
    }
    if (form.business_justification.length < 50) {
      stepError.value = t('Business justification must be at least 50 characters.')
      return false
    }
    if (!form.date_end) {
      stepError.value = t('End date is required.')
      return false
    }
  }
  return true
}

const handleSubmit = () => send(true)

const send = (submit) => {
  form
    .transform(data => ({
      ...data,
      submit,
      // Only send fully filled controls, and only when they are relevant
      compensating_controls: needsControls.value
        ? data.compensating_controls.filter(c => c.type && c.description)
        : [],
    }))
  if (isEdit.value) {
    form.put(route('exceptions.update', props.exception.id))
  } else {
    form.post(route('exceptions.store'))
  }
}
</script>
