<template>
  <AuthenticatedLayout>
    <template #header>
      <h1 class="page-title">{{ t('Administration') }} · {{ t('Approval rules') }}</h1>
      <div class="topbar-actions">
        <button class="btn btn-primary" @click="openCreate" :disabled="maxRules && rules.length >= maxRules">{{ t('+ New rule') }}</button>
      </div>
    </template>

    <AdminTabs />

    <div class="results-summary">
      {{ t('Rules are evaluated by priority (lowest first); the first rule whose conditions all match decides the approval steps.') }}
      {{ t("Without a match: requester's manager + a security reviewer.") }}
      <span v-if="maxRules"> · {{ t(':count / :max rules on your plan', { count: rules.length, max: maxRules }) }}</span>
    </div>

    <div class="table-container">
      <table class="data-table">
        <thead>
          <tr><th>{{ t('Priority') }}</th><th>{{ t('Name') }}</th><th>{{ t('Conditions') }}</th><th>{{ t('Steps') }}</th><th>{{ t('Active') }}</th><th></th></tr>
        </thead>
        <tbody>
          <tr v-for="rule in rules" :key="rule.id">
            <td class="mono">{{ rule.priority }}</td>
            <td><strong>{{ rule.name }}</strong><div v-if="rule.description" class="field-hint">{{ rule.description }}</div></td>
            <td>{{ describeConditions(rule.conditions) }}</td>
            <td>
              <div v-for="(step, i) in rule.steps_config" :key="i">{{ i + 1 }}. {{ describeStep(step) }}</div>
            </td>
            <td><span :class="rule.is_active ? 'badge-met' : 'badge-unmet'">{{ rule.is_active ? t('Yes') : t('No') }}</span></td>
            <td class="text-right">
              <button class="btn btn-xs btn-ghost" @click="openEdit(rule)">{{ t('Edit') }}</button>
              <button class="btn btn-xs btn-reject" @click="destroy(rule)">{{ t('Delete') }}</button>
            </td>
          </tr>
          <tr v-if="rules.length === 0">
            <td colspan="6" class="empty-state">{{ t('No rules: every request uses the fallback flow.') }}</td>
          </tr>
        </tbody>
      </table>
    </div>

    <Modal :show="showModal" @close="showModal = false">
      <template #title>{{ editing ? t('Edit approval rule') : t('New approval rule') }}</template>
      <form @submit.prevent="save">
        <div class="form-row">
          <div class="form-group">
            <label class="form-label">{{ t('Name') }} <span class="required">*</span></label>
            <input v-model="form.name" class="form-input" required />
            <div v-if="form.errors.name" class="field-error">{{ form.errors.name }}</div>
          </div>
          <div class="form-group">
            <label class="form-label">{{ t('Priority') }} <span class="required">*</span></label>
            <input v-model.number="form.priority" type="number" min="1" max="1000" class="form-input" required />
          </div>
        </div>
        <div class="form-group">
          <label class="form-label">{{ t('Description') }}</label>
          <input v-model="form.description" class="form-input" />
        </div>
        <label class="form-label"><input type="checkbox" v-model="form.is_active" /> {{ t('Active') }}</label>

        <h3 class="section-subtitle mt-3">{{ t('Conditions') }} <span class="field-hint">{{ t('(empty = any)') }}</span></h3>
        <div class="form-group">
          <label class="form-label">{{ t('Risk level') }}</label>
          <div class="radio-group">
            <label v-for="v in options.riskLevels" :key="v" class="radio-option" :class="{ 'radio-selected': form.conditions.risk_level.includes(v) }">
              <input type="checkbox" class="sr-only" :value="v" v-model="form.conditions.risk_level" /> {{ v }}
            </label>
          </div>
        </div>
        <div class="form-group">
          <label class="form-label">{{ t('Environment') }}</label>
          <div class="radio-group">
            <label v-for="v in options.environments" :key="v" class="radio-option" :class="{ 'radio-selected': form.conditions.environment.includes(v) }">
              <input type="checkbox" class="sr-only" :value="v" v-model="form.conditions.environment" /> {{ v.toUpperCase() }}
            </label>
          </div>
        </div>
        <div class="form-group">
          <label class="form-label">{{ t('Exception type') }}</label>
          <div class="radio-group">
            <label v-for="(label, v) in options.types" :key="v" class="radio-option" :class="{ 'radio-selected': form.conditions.type.includes(v) }">
              <input type="checkbox" class="sr-only" :value="v" v-model="form.conditions.type" /> {{ label }}
            </label>
          </div>
        </div>
        <div class="form-group">
          <label class="form-label">{{ t('External vendor involved') }}</label>
          <select v-model="form.conditions.has_vendor" class="form-select sm">
            <option :value="null">{{ t('Any') }}</option>
            <option value="yes">{{ t('Yes') }}</option>
            <option value="no">{{ t('No') }}</option>
          </select>
        </div>

        <h3 class="section-subtitle mt-3">{{ t('Approval steps (in order)') }}</h3>
        <div v-for="(step, i) in form.steps" :key="i" class="control-form-row">
          <span class="mono">{{ i + 1 }}.</span>
          <select v-model="step.approver_type" class="form-select sm">
            <option value="role">{{ t('Role') }}</option>
            <option value="dynamic_owner">{{ t('Asset owner') }}</option>
            <option value="user">{{ t('Specific user') }}</option>
          </select>
          <select v-if="step.approver_type === 'role'" v-model="step.role" class="form-select sm" required>
            <option v-for="r in options.roles" :key="r" :value="r">{{ r.replace(/_/g, ' ') }}</option>
          </select>
          <select v-if="step.approver_type === 'user'" v-model="step.approver_id" class="form-select sm" required>
            <option v-for="u in options.users" :key="u.id" :value="u.id">{{ u.name }}</option>
          </select>
          <input v-model.number="step.timeout_hours" type="number" min="1" max="720" class="form-input" style="width:80px" :title="t('Timeout (hours)')" />
          <span class="field-hint">{{ t('h') }}</span>
          <input
            v-if="step.approver_type === 'role'"
            v-model.number="step.quorum_required_count"
            type="number" min="2" max="10" :placeholder="t('quorum')"
            class="form-input" style="width:90px"
            :title="t('Number of different approvers of this role required (leave empty for one)')"
          />
          <button type="button" class="btn btn-xs btn-ghost" @click="form.steps.splice(i, 1)" :disabled="form.steps.length === 1">✕</button>
        </div>
        <button type="button" class="btn btn-ghost btn-sm" @click="addStep">{{ t('+ Add step') }}</button>
        <div v-for="(msg, key) in stepErrors" :key="key" class="field-error">{{ msg }}</div>

        <div class="modal-actions">
          <button type="button" class="btn btn-ghost" @click="showModal = false">{{ t('Cancel') }}</button>
          <button type="submit" class="btn btn-primary" :disabled="form.processing">{{ t('Save') }}</button>
        </div>
      </form>
    </Modal>
  </AuthenticatedLayout>
</template>

<script setup>
import { ref, computed } from 'vue'
import { router, useForm } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import AdminTabs from '@/Components/AdminTabs.vue'
import Modal from '@/Components/Modal.vue'
import { t } from '@/i18n.js'

const props = defineProps({
  rules:    { type: Array, default: () => [] },
  options:  { type: Object, required: true },
  maxRules: { type: Number, default: null },
})

const newStep = () => ({ approver_type: 'role', role: 'manager', approver_id: null, timeout_hours: 24, quorum_required_count: null })
const blank = () => ({
  name: '', description: '', priority: (props.rules.at(-1)?.priority ?? 0) + 10, is_active: true,
  conditions: { risk_level: [], environment: [], type: [], has_vendor: null },
  steps: [newStep()],
})

const showModal = ref(false)
const editing   = ref(null)
const form      = useForm(blank())

const stepErrors = computed(() => Object.fromEntries(
  Object.entries(form.errors).filter(([k]) => k.startsWith('steps') || k.startsWith('conditions'))
))

const toForm = (rule) => ({
  name: rule.name,
  description: rule.description ?? '',
  priority: rule.priority,
  is_active: !!rule.is_active,
  conditions: {
    risk_level:  [].concat(rule.conditions?.risk_level ?? []),
    environment: [].concat(rule.conditions?.environment ?? []),
    type:        [].concat(rule.conditions?.type ?? []),
    has_vendor:  rule.conditions?.has_vendor === undefined ? null : (rule.conditions.has_vendor ? 'yes' : 'no'),
  },
  steps: (rule.steps_config ?? []).map(s => ({ ...newStep(), ...s, quorum_required_count: s.quorum_required_count ?? null })),
})

const openCreate = () => { editing.value = null; form.defaults(blank()).reset(); form.clearErrors(); showModal.value = true }
const openEdit   = (rule) => { editing.value = rule; form.defaults(toForm(rule)).reset(); form.clearErrors(); showModal.value = true }
const addStep    = () => form.steps.push(newStep())

const save = () => {
  const options = { preserveScroll: true, onSuccess: () => { showModal.value = false } }
  editing.value
    ? form.put(route('admin.rules.update', editing.value.id), options)
    : form.post(route('admin.rules.store'), options)
}

const destroy = (rule) => {
  if (confirm(t('Delete rule ":name"?', { name: rule.name }))) {
    router.delete(route('admin.rules.destroy', rule.id), { preserveScroll: true })
  }
}

const userName = (id) => props.options.users.find(u => u.id === id)?.name ?? t('unknown user')
const describeStep = (s) => {
  const who = s.approver_type === 'role' ? s.role.replace(/_/g, ' ')
            : s.approver_type === 'dynamic_owner' ? t('asset owner')
            : userName(s.approver_id)
  const quorum = s.quorum_required_count ? ' ' + t('×:count (quorum)', { count: s.quorum_required_count }) : ''
  return `${who}${quorum} · ${t(':hoursh', { hours: s.timeout_hours })}`
}
const describeConditions = (c) => {
  if (!c || Object.keys(c).length === 0) return t('Any request')
  const parts = []
  if (c.risk_level)  parts.push(t('risk :values', { values: [].concat(c.risk_level).join('/') }))
  if (c.environment) parts.push(t('env :values', { values: [].concat(c.environment).join('/').toUpperCase() }))
  if (c.type)        parts.push(t('type :values', { values: [].concat(c.type).map(ty => props.options.types[ty] ?? ty).join('/') }))
  if (c.has_vendor !== undefined) parts.push(c.has_vendor ? t('with vendor') : t('no vendor'))
  return parts.join(' · ')
}
</script>
