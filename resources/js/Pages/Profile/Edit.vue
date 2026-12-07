<template>
  <Head :title="t('Profile')" />

  <AuthenticatedLayout>
    <template #header>
      <h1 class="page-title">{{ t('Profile') }}</h1>
    </template>

    <div class="profile-grid">
      <!-- Profile information -->
      <section class="detail-card">
        <h2 class="section-title">{{ t('Profile information') }}</h2>
        <form @submit.prevent="profileForm.patch(route('profile.update'), { preserveScroll: true })">
          <div class="form-group">
            <label class="form-label" for="name">{{ t('Name') }}</label>
            <input id="name" v-model="profileForm.name" class="form-input" required autocomplete="name" />
            <div v-if="profileForm.errors.name" class="field-error">{{ profileForm.errors.name }}</div>
          </div>
          <div class="form-group">
            <label class="form-label" for="email">{{ t('E-mail') }}</label>
            <input id="email" v-model="profileForm.email" type="email" class="form-input" required autocomplete="username" />
            <div v-if="profileForm.errors.email" class="field-error">{{ profileForm.errors.email }}</div>
          </div>
          <div class="form-group">
            <label class="form-label" for="locale">{{ t('Language') }}</label>
            <select id="locale" v-model="profileForm.locale" class="form-select">
              <option value="">{{ t('Organization default') }}</option>
              <option v-for="(label, code) in $page.props.locales" :key="code" :value="code">{{ label }}</option>
            </select>
          </div>
          <div v-if="mustVerifyEmail && user.email_verified_at === null" class="text-muted-sm">
            {{ t('Your e-mail address is unverified.') }}
            <Link :href="route('verification.send')" method="post" as="button" class="link-id">{{ t('Resend the verification e-mail.') }}</Link>
          </div>
          <div class="form-actions">
            <button class="btn btn-primary" :disabled="profileForm.processing">{{ t('Save') }}</button>
          </div>
        </form>
      </section>

      <!-- Two-factor -->
      <section class="detail-card" id="two-factor">
        <h2 class="section-title">
          {{ t('Two-factor sign-in') }}
          <span v-if="twoFactor.enabled" class="badge-met">{{ t('On') }}</span>
          <span v-else class="badge-unmet">{{ t('Off') }}</span>
        </h2>
        <p class="text-muted-sm">
          {{ t('After your password, you will be asked for a 6-digit code from an authenticator app (Microsoft Authenticator, Google Authenticator, 1Password, Authy…).') }}
        </p>
        <p v-if="twoFactor.required && !twoFactor.enabled" class="flash flash-error inline-flash">
          {{ t('Your organization requires two-factor sign-in.') }}
        </p>

        <!-- Recovery codes just generated -->
        <div v-if="twoFactor.recoveryCodes?.length" class="recovery-box">
          <strong>{{ t('Save these recovery codes somewhere safe.') }}</strong>
          <p class="text-muted-sm">{{ t('Each one lets you sign in once if you lose your phone. They will not be shown again.') }}</p>
          <div class="recovery-codes mono">
            <span v-for="c in twoFactor.recoveryCodes" :key="c">{{ c }}</span>
          </div>
        </div>

        <!-- Setup in progress -->
        <div v-if="twoFactor.pending" class="two-factor-setup">
          <img v-if="qrDataUrl" :src="qrDataUrl" alt="QR code" class="qr" width="180" height="180" />
          <div>
            <p class="text-muted-sm">{{ t('Scan the QR code with your app, or enter this key manually:') }}</p>
            <code class="secret mono">{{ twoFactor.secret }}</code>
            <form @submit.prevent="confirmForm.post(route('two-factor.confirm'), { preserveScroll: true, onSuccess: () => confirmForm.reset() })" class="mt-3">
              <label class="form-label" for="code">{{ t('Code from the app') }}</label>
              <div class="inline-row">
                <input id="code" v-model="confirmForm.code" class="form-input code-input" inputmode="numeric" autocomplete="one-time-code" maxlength="6" placeholder="123456" />
                <button class="btn btn-primary" :disabled="confirmForm.processing">{{ t('Confirm') }}</button>
              </div>
              <div v-if="confirmForm.errors.code" class="field-error">{{ confirmForm.errors.code }}</div>
            </form>
          </div>
        </div>

        <!-- Password-protected actions -->
        <form v-if="!twoFactor.pending" @submit.prevent class="mt-3">
          <label class="form-label" for="tf-password">{{ t('Current password') }}</label>
          <div class="inline-row">
            <input id="tf-password" v-model="passwordForm.password" type="password" class="form-input" autocomplete="current-password" />
            <button v-if="!twoFactor.enabled" class="btn btn-primary" :disabled="passwordForm.processing" @click="tf('post', 'two-factor.enable')">{{ t('Turn on') }}</button>
            <template v-else>
              <button class="btn btn-secondary" :disabled="passwordForm.processing" @click="tf('post', 'two-factor.recovery-codes')">{{ t('New recovery codes') }}</button>
              <button v-if="!twoFactor.required" class="btn btn-danger" :disabled="passwordForm.processing" @click="tf('delete', 'two-factor.disable')">{{ t('Turn off') }}</button>
            </template>
          </div>
          <div v-if="passwordForm.errors.password" class="field-error">{{ passwordForm.errors.password }}</div>
          <p v-if="twoFactor.enabled && twoFactor.remaining !== null" class="text-muted-sm mt-2">
            {{ t(':count recovery codes left.', { count: twoFactor.remaining }) }}
          </p>
        </form>
      </section>

      <!-- Password -->
      <section class="detail-card">
        <h2 class="section-title">{{ t('Change password') }}</h2>
        <form @submit.prevent="pwForm.put(route('password.update'), { preserveScroll: true, onSuccess: () => pwForm.reset() })">
          <div class="form-group">
            <label class="form-label" for="current_password">{{ t('Current password') }}</label>
            <input id="current_password" v-model="pwForm.current_password" type="password" class="form-input" autocomplete="current-password" />
            <div v-if="pwForm.errors.current_password" class="field-error">{{ pwForm.errors.current_password }}</div>
          </div>
          <div class="form-row">
            <div class="form-group">
              <label class="form-label" for="password">{{ t('New password') }}</label>
              <input id="password" v-model="pwForm.password" type="password" class="form-input" autocomplete="new-password" />
              <div v-if="pwForm.errors.password" class="field-error">{{ pwForm.errors.password }}</div>
            </div>
            <div class="form-group">
              <label class="form-label" for="password_confirmation">{{ t('Confirm password') }}</label>
              <input id="password_confirmation" v-model="pwForm.password_confirmation" type="password" class="form-input" autocomplete="new-password" />
            </div>
          </div>
          <div class="form-actions">
            <button class="btn btn-primary" :disabled="pwForm.processing">{{ t('Update password') }}</button>
          </div>
        </form>
      </section>

      <!-- Delete account -->
      <section class="detail-card">
        <h2 class="section-title">{{ t('Delete account') }}</h2>
        <p class="text-muted-sm">{{ t('Your account is removed. Your past decisions stay in the audit log.') }}</p>
        <form @submit.prevent="deleteAccount" class="mt-3">
          <label class="form-label" for="delete-password">{{ t('Current password') }}</label>
          <div class="inline-row">
            <input id="delete-password" v-model="deleteForm.password" type="password" class="form-input" autocomplete="current-password" />
            <button class="btn btn-danger" :disabled="deleteForm.processing">{{ t('Delete account') }}</button>
          </div>
          <div v-if="deleteForm.errors.password" class="field-error">{{ deleteForm.errors.password }}</div>
        </form>
      </section>
    </div>
  </AuthenticatedLayout>
</template>

<script setup>
import { ref, watch } from 'vue'
import { Head, Link, useForm, usePage } from '@inertiajs/vue3'
import QRCode from 'qrcode'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import { t } from '@/i18n.js'

const props = defineProps({
  mustVerifyEmail: { type: Boolean },
  status:          { type: String },
  twoFactor:       { type: Object, default: () => ({}) },
})

const user = usePage().props.auth.user

const profileForm  = useForm({ name: user.name, email: user.email, locale: user.locale ?? '' })
const pwForm       = useForm({ current_password: '', password: '', password_confirmation: '' })
const deleteForm   = useForm({ password: '' })
const passwordForm = useForm({ password: '' })
const confirmForm  = useForm({ code: '' })

const tf = (method, routeName) => {
  passwordForm.submit(method, route(routeName), {
    preserveScroll: true,
    onSuccess: () => passwordForm.reset(),
  })
}

const deleteAccount = () => {
  if (!confirm(t('Delete your account? This cannot be undone.'))) return
  deleteForm.delete(route('profile.destroy'), { onFinish: () => deleteForm.reset() })
}

// QR code is rendered in the browser: the secret never leaves the page
const qrDataUrl = ref(null)
watch(() => props.twoFactor.uri, async (uri) => {
  qrDataUrl.value = uri ? await QRCode.toDataURL(uri, { margin: 1, width: 180 }) : null
}, { immediate: true })
</script>
