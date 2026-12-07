<template>
  <AuthenticatedLayout>
    <template #header>
      <h1 class="page-title">Administration · Organization</h1>
    </template>

    <AdminTabs />

    <div class="detail-layout">
      <div class="detail-main">
        <div class="detail-card">
          <h2 class="section-title">Settings</h2>
          <form @submit.prevent="form.put(route('admin.organization.update'), { preserveScroll: true })">
            <div class="form-group">
              <label class="form-label">Organization name <span class="required">*</span></label>
              <input v-model="form.name" class="form-input" required />
              <div v-if="form.errors.name" class="field-error">{{ form.errors.name }}</div>
            </div>
            <div class="form-group">
              <label class="form-label">Time zone</label>
              <select v-model="form.timezone" class="form-select">
                <option v-for="tz in timezones" :key="tz" :value="tz">{{ tz }}</option>
              </select>
            </div>
            <div class="form-row">
              <div class="form-group">
                <label class="form-label">Extensions allowed per exception</label>
                <input v-model.number="form.max_extensions_default" type="number" min="0" max="10" class="form-input" />
                <div class="field-hint">Beyond this, a Security Reviewer must re-approve.</div>
              </div>
              <div class="form-group">
                <label class="form-label">Periodic review (days)</label>
                <input v-model.number="form.periodic_review_days" type="number" min="0" max="365" class="form-input" />
                <div class="field-hint">Security re-confirms active exceptions this often. 0 = off.</div>
              </div>
              <div class="form-group">
                <label class="form-label">Data retention (years)</label>
                <input v-model.number="form.data_retention_years" type="number" min="1" max="20" class="form-input" />
                <div class="field-hint">Finished exceptions are anonymized after this period. The audit log is kept.</div>
              </div>
            </div>
            <div v-for="(msg, key) in form.errors" :key="key" class="field-error">{{ msg }}</div>
            <div class="modal-actions">
              <button type="submit" class="btn btn-primary" :disabled="form.processing">Save settings</button>
            </div>
          </form>
        </div>
      </div>
      <aside class="detail-sidebar">
        <div class="sidebar-card">
          <h2 class="section-title">Plan: {{ organization.plan }}</h2>
          <div class="risk-grid">
            <div>Users: <strong>{{ usage.users }} / {{ organization.max_users }}</strong></div>
            <div>Open exceptions: <strong>{{ usage.open }} / {{ organization.max_active_exceptions }}</strong></div>
            <div>Approval rules: <strong>{{ usage.rules }} / {{ organization.max_approval_rules }}</strong></div>
          </div>
          <p class="field-hint mt-2">Plan limits are managed by the platform administrator.</p>
        </div>
      </aside>
    </div>
  </AuthenticatedLayout>
</template>

<script setup>
import { useForm } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import AdminTabs from '@/Components/AdminTabs.vue'

const props = defineProps({
  organization: { type: Object, required: true },
  usage:        { type: Object, required: true },
  timezones:    { type: Array, default: () => [] },
})

const form = useForm({
  name:                   props.organization.name,
  timezone:               props.organization.timezone ?? 'UTC',
  max_extensions_default: props.organization.max_extensions_default,
  periodic_review_days:   props.organization.periodic_review_days,
  data_retention_years:   props.organization.data_retention_years,
})
</script>
