<script setup>
import { ref, nextTick } from 'vue'
import GuestLayout from '@/Layouts/GuestLayout.vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import { t } from '@/i18n.js'

const useRecovery = ref(false)
const form = useForm({ code: '', recovery_code: '' })
const codeInput = ref(null)
const recoveryInput = ref(null)

const toggle = async () => {
  useRecovery.value = !useRecovery.value
  form.clearErrors()
  form.reset()
  await nextTick()
  ;(useRecovery.value ? recoveryInput : codeInput).value?.focus()
}

const submit = () => form.post(route('two-factor.login'), { onFinish: () => form.reset() })
</script>

<template>
  <GuestLayout>
    <Head :title="t('Two-factor sign-in')" />

    <form @submit.prevent="submit" class="auth-form">
      <h2 class="form-title" style="margin-bottom: 8px; font-size: 20px; font-weight: 600;">{{ t('Two-factor sign-in') }}</h2>
      <p class="text-muted-sm" style="margin-bottom: 20px;">
        {{ useRecovery
          ? t('Enter one of your recovery codes.')
          : t('Enter the 6-digit code from your authenticator app.') }}
      </p>

      <div v-if="!useRecovery" class="form-group">
        <label for="code" class="form-label">{{ t('Code') }}</label>
        <input id="code" ref="codeInput" v-model="form.code" class="form-input code-input" inputmode="numeric"
               autocomplete="one-time-code" maxlength="6" autofocus placeholder="123456" />
      </div>
      <div v-else class="form-group">
        <label for="recovery_code" class="form-label">{{ t('Recovery code') }}</label>
        <input id="recovery_code" ref="recoveryInput" v-model="form.recovery_code" class="form-input mono" autocomplete="off" placeholder="abcde-12345" />
      </div>
      <div v-if="form.errors.code" class="field-error">{{ form.errors.code }}</div>

      <button type="submit" class="btn btn-primary" style="width: 100%; justify-content: center; margin-top: 20px;" :disabled="form.processing">
        {{ t('Verify') }}
      </button>

      <div style="display: flex; justify-content: space-between; margin-top: 16px; font-size: 13px;">
        <button type="button" class="link-id" @click="toggle">
          {{ useRecovery ? t('Use an authenticator code') : t('Use a recovery code') }}
        </button>
        <Link :href="route('login')" class="link-id">{{ t('Back to sign in') }}</Link>
      </div>
    </form>
  </GuestLayout>
</template>
