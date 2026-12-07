<template>
  <AuthenticatedLayout>
    <template #header>
      <h1 class="page-title">{{ t('Administration') }} · {{ t('Organization') }}</h1>
    </template>

    <AdminTabs />

    <div class="detail-layout">
      <div class="detail-main">
        <!-- General -->
        <div class="detail-card">
          <h2 class="section-title">{{ t('Settings') }}</h2>
          <form @submit.prevent="form.put(route('admin.organization.update'), { preserveScroll: true })">
            <div class="form-group">
              <label class="form-label">{{ t('Organization name') }} <span class="required">*</span></label>
              <input v-model="form.name" class="form-input" required />
              <div v-if="form.errors.name" class="field-error">{{ form.errors.name }}</div>
            </div>
            <div class="form-row">
              <div class="form-group">
                <label class="form-label">{{ t('Language') }}</label>
                <select v-model="form.locale" class="form-select">
                  <option v-for="(label, code) in $page.props.locales" :key="code" :value="code">{{ label }}</option>
                </select>
                <div class="field-hint">{{ t('Default for users who have not chosen one.') }}</div>
              </div>
              <div class="form-group">
                <label class="form-label">{{ t('Time zone') }}</label>
                <select v-model="form.timezone" class="form-select">
                  <option v-for="tz in timezones" :key="tz" :value="tz">{{ tz }}</option>
                </select>
              </div>
            </div>
            <div class="form-row">
              <div class="form-group">
                <label class="form-label">{{ t('Extensions allowed per exception') }}</label>
                <input v-model.number="form.max_extensions_default" type="number" min="0" max="10" class="form-input" />
                <div class="field-hint">{{ t('Beyond this, a Security Reviewer must re-approve.') }}</div>
              </div>
              <div class="form-group">
                <label class="form-label">{{ t('Periodic review (days)') }}</label>
                <input v-model.number="form.periodic_review_days" type="number" min="0" max="365" class="form-input" />
                <div class="field-hint">{{ t('Security re-confirms active exceptions this often. 0 = off.') }}</div>
              </div>
            </div>
            <div class="form-row">
              <div class="form-group">
                <label class="form-label">{{ t('Data retention (years)') }}</label>
                <input v-model.number="form.data_retention_years" type="number" min="1" max="20" class="form-input" />
                <div class="field-hint">{{ t('Finished exceptions are anonymized after this period. The audit log is kept.') }}</div>
              </div>
            </div>
            <div v-for="(msg, key) in form.errors" :key="key" class="field-error">{{ msg }}</div>
            <div class="modal-actions">
              <button type="submit" class="btn btn-primary" :disabled="form.processing">{{ t('Save settings') }}</button>
            </div>
          </form>
        </div>

        <!-- Security -->
        <div class="detail-card">
          <h2 class="section-title">{{ t('Sign-in security') }}</h2>
          <form @submit.prevent="security.put(route('admin.organization.security'), { preserveScroll: true, onSuccess: () => security.reset('sso.client_secret') })">
            <label class="check-row">
              <input type="checkbox" v-model="security.require_two_factor" />
              <span>
                <strong>{{ t('Require two-factor sign-in') }}</strong>
                <span class="field-hint block">
                  {{ t('Users without it must set it up before using the app. Users signing in with SSO are exempt (your identity provider handles MFA).') }}
                  <template v-if="securityProps.users_without_2fa"> {{ t(':count active users have not set it up yet.', { count: securityProps.users_without_2fa }) }}</template>
                </span>
              </span>
            </label>

            <h3 class="section-subtitle mt-4">{{ t('Single sign-on (OpenID Connect)') }}</h3>
            <p class="field-hint">{{ t('Works with Microsoft Entra ID (Azure AD), Google Workspace, Okta, Auth0, Keycloak and any OpenID Connect provider. Register AEC in your provider with this redirect URI:') }}</p>
            <code class="secret mono">{{ securityProps.redirect_uri }}</code>

            <label class="check-row mt-3">
              <input type="checkbox" v-model="security.sso.enabled" />
              <strong>{{ t('Enable single sign-on') }}</strong>
            </label>

            <template v-if="security.sso.enabled">
              <div class="form-group">
                <label class="form-label">{{ t('Issuer URL') }} <span class="required">*</span></label>
                <input v-model="security.sso.issuer" class="form-input" placeholder="https://login.microsoftonline.com/<tenant-id>/v2.0" />
                <div v-if="security.errors['sso.issuer']" class="field-error">{{ security.errors['sso.issuer'] }}</div>
              </div>
              <div class="form-row">
                <div class="form-group">
                  <label class="form-label">{{ t('Client ID') }} <span class="required">*</span></label>
                  <input v-model="security.sso.client_id" class="form-input" autocomplete="off" />
                  <div v-if="security.errors['sso.client_id']" class="field-error">{{ security.errors['sso.client_id'] }}</div>
                </div>
                <div class="form-group">
                  <label class="form-label">{{ t('Client secret') }}</label>
                  <input v-model="security.sso.client_secret" type="password" class="form-input" autocomplete="new-password"
                         :placeholder="securityProps.sso.has_secret ? t('Stored — leave blank to keep it') : ''" />
                </div>
              </div>
              <div class="form-group">
                <label class="form-label">{{ t('E-mail domains') }}</label>
                <input v-model="security.sso.allowed_domains" class="form-input" placeholder="acme.com, acme.es" />
                <div class="field-hint">{{ t('People with these domains are sent to your provider from the sign-in page.') }}</div>
                <div v-if="security.errors['sso.allowed_domains']" class="field-error">{{ security.errors['sso.allowed_domains'] }}</div>
              </div>
              <label class="check-row">
                <input type="checkbox" v-model="security.sso.auto_provision" />
                <span>{{ t('Create accounts automatically (as Requester) for new people from these domains') }}</span>
              </label>
              <label class="check-row">
                <input type="checkbox" v-model="security.sso.enforce" />
                <span>{{ t('Disable password sign-in (administrators keep it as a fallback)') }}</span>
              </label>
            </template>

            <div class="modal-actions">
              <button type="submit" class="btn btn-primary" :disabled="security.processing">{{ t('Save security settings') }}</button>
            </div>
          </form>
        </div>
      </div>

      <aside class="detail-sidebar">
        <div class="sidebar-card">
          <h2 class="section-title">{{ t('Plan') }}: {{ organization.plan }}</h2>
          <div class="risk-grid">
            <div>{{ t('Users') }}: <strong>{{ usage.users }} / {{ organization.max_users }}</strong></div>
            <div>{{ t('Open exceptions') }}: <strong>{{ usage.open }} / {{ organization.max_active_exceptions }}</strong></div>
            <div>{{ t('Approval rules') }}: <strong>{{ usage.rules }} / {{ organization.max_approval_rules }}</strong></div>
          </div>
          <p class="field-hint mt-2">{{ t('Plan limits are managed by the platform administrator.') }}</p>
        </div>
      </aside>
    </div>
  </AuthenticatedLayout>
</template>

<script setup>
import { useForm } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import AdminTabs from '@/Components/AdminTabs.vue'
import { t } from '@/i18n.js'

const props = defineProps({
  organization: { type: Object, required: true },
  usage:        { type: Object, required: true },
  timezones:    { type: Array, default: () => [] },
  security:     { type: Object, required: true },
})

const securityProps = props.security

const form = useForm({
  name:                   props.organization.name,
  locale:                 props.organization.locale ?? 'en',
  timezone:               props.organization.timezone ?? 'UTC',
  max_extensions_default: props.organization.max_extensions_default,
  periodic_review_days:   props.organization.periodic_review_days,
  data_retention_years:   props.organization.data_retention_years,
})

const security = useForm({
  require_two_factor: props.security.require_two_factor,
  sso: {
    enabled:         props.security.sso.enabled,
    issuer:          props.security.sso.issuer,
    client_id:       props.security.sso.client_id,
    client_secret:   '',
    allowed_domains: props.security.sso.allowed_domains,
    auto_provision:  props.security.sso.auto_provision,
    enforce:         props.security.sso.enforce,
  },
})
</script>
