<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { t } from '@/i18n.js';

defineProps({
    canResetPassword: { type: Boolean },
    status:           { type: String },
    demo:             { type: Boolean, default: false },
});

const form = useForm({
    email: '',
    password: '',
    remember: false,
});

const ssoForm = useForm({ email: '' });
const signInWithSso = () => {
    ssoForm.email = form.email;
    ssoForm.post(route('sso.start'));
};

const submit = () => {
    form.post(route('login'), {
        onFinish: () => form.reset('password'),
    });
};
</script>

<template>
    <GuestLayout>
        <Head :title="t('Sign in')" />

        <div v-if="status" class="flash flash-success" style="margin-bottom: 20px;">
            <span>{{ status }}</span>
        </div>

        <form @submit.prevent="submit" class="auth-form">
            <h2 class="form-title" style="margin-bottom: 24px; font-size: 20px; font-weight: 600;">{{ t('Sign in') }}</h2>
            
            <div class="form-group">
                <label for="email" class="form-label">{{ t('E-mail address') }}</label>
                <input
                    id="email"
                    type="email"
                    class="form-input"
                    v-model="form.email"
                    required
                    autofocus
                    autocomplete="username"
                    placeholder="name@company.com"
                />
                <div v-if="form.errors.email" class="field-error">{{ form.errors.email }}</div>
            </div>

            <div class="form-group mt-4">
                <div class="label-row" style="display: flex; justify-content: space-between;">
                    <label for="password" class="form-label">{{ t('Password') }}</label>
                </div>
                <input
                    id="password"
                    type="password"
                    class="form-input"
                    v-model="form.password"
                    required
                    autocomplete="current-password"
                    placeholder="••••••••"
                />
                <div v-if="form.errors.password" class="field-error">{{ form.errors.password }}</div>
            </div>

            <div class="form-options mt-4" style="display: flex; justify-content: space-between; align-items: center;">
                <label style="display: flex; align-items: center; gap: 8px; font-size: 13px; color: var(--text-muted); cursor: pointer;">
                    <input type="checkbox" v-model="form.remember" style="accent-color: var(--accent); cursor: pointer;" />
                    {{ t('Remember me') }}
                </label>
                
                <Link
                    v-if="canResetPassword"
                    :href="route('password.request')"
                    class="link-id"
                    style="font-size: 13px;"
                >
                    {{ t('Forgot password?') }}
                </Link>
            </div>

            <div class="mt-4" style="margin-top: 24px;">
                <button
                    type="submit"
                    class="btn btn-primary"
                    style="width: 100%; justify-content: center;"
                    :disabled="form.processing"
                >
                    {{ form.processing ? t('Signing in…') : t('Sign in to AEC') }}
                </button>
            </div>
            
            <div class="sso-divider"><span>{{ t('or') }}</span></div>
            <button type="button" class="btn btn-secondary" style="width: 100%; justify-content: center;"
                    :disabled="ssoForm.processing" @click="signInWithSso">
                {{ t('Sign in with SSO') }}
            </button>
            <div v-if="ssoForm.errors.email" class="field-error">{{ ssoForm.errors.email }}</div>
            <p class="field-hint" style="margin-top: 6px;">{{ t('Type your work e-mail above, then choose single sign-on.') }}</p>

            <!-- Demo Helper (local environment only) -->
            <div v-if="demo" class="demo-credentials mt-4" style="margin-top: 32px; padding-top: 16px; border-top: 1px solid var(--border-subtle);">
                <p class="text-xs text-muted" style="margin-bottom: 8px;">{{ t('Demo accounts (password: password)') }}</p>
                <div class="demo-badges" style="display: flex; gap: 6px; flex-wrap: wrap;">
                    <button type="button" class="badge badge-env" style="cursor: pointer; border: none; background: var(--bg-hover);" @click="form.email='requester@acme.local'">{{ t('Requester') }}</button>
                    <button type="button" class="badge badge-env" style="cursor: pointer; border: none; background: var(--bg-hover);" @click="form.email='manager@acme.local'">{{ t('Manager') }}</button>
                    <button type="button" class="badge badge-env" style="cursor: pointer; border: none; background: var(--bg-hover);" @click="form.email='security@acme.local'">{{ t('Security') }}</button>
                </div>
            </div>
        </form>
    </GuestLayout>
</template>
