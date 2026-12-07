<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { t } from '@/i18n.js';

const form = useForm({
    name: '',
    organization: '',
    email: '',
    password: '',
    password_confirmation: '',
});

const submit = () => {
    form.post(route('register'), {
        onFinish: () => form.reset('password', 'password_confirmation'),
    });
};
</script>

<template>
    <GuestLayout>
        <Head :title="t('Create account')" />

        <form @submit.prevent="submit" class="auth-form">
            <h2 class="form-title" style="margin-bottom: 24px; font-size: 20px; font-weight: 600;">{{ t('Create account') }}</h2>

            <div class="form-group">
                <label for="name" class="form-label">{{ t('Name') }}</label>
                <input
                    id="name"
                    type="text"
                    class="form-input"
                    v-model="form.name"
                    required
                    autofocus
                    autocomplete="name"
                />
                <div v-if="form.errors.name" class="field-error">{{ form.errors.name }}</div>
            </div>

            <div class="form-group mt-4">
                <label for="organization" class="form-label">{{ t('Organization') }}</label>
                <input
                    id="organization"
                    type="text"
                    class="form-input"
                    v-model="form.organization"
                    autocomplete="organization"
                />
                <div v-if="form.errors.organization" class="field-error">{{ form.errors.organization }}</div>
            </div>

            <div class="form-group mt-4">
                <label for="email" class="form-label">{{ t('E-mail address') }}</label>
                <input
                    id="email"
                    type="email"
                    class="form-input"
                    v-model="form.email"
                    required
                    autocomplete="username"
                    placeholder="name@company.com"
                />
                <div v-if="form.errors.email" class="field-error">{{ form.errors.email }}</div>
            </div>

            <div class="form-group mt-4">
                <label for="password" class="form-label">{{ t('Password') }}</label>
                <input
                    id="password"
                    type="password"
                    class="form-input"
                    v-model="form.password"
                    required
                    autocomplete="new-password"
                    placeholder="••••••••"
                />
                <div v-if="form.errors.password" class="field-error">{{ form.errors.password }}</div>
            </div>

            <div class="form-group mt-4">
                <label for="password_confirmation" class="form-label">{{ t('Confirm password') }}</label>
                <input
                    id="password_confirmation"
                    type="password"
                    class="form-input"
                    v-model="form.password_confirmation"
                    required
                    autocomplete="new-password"
                    placeholder="••••••••"
                />
                <div v-if="form.errors.password_confirmation" class="field-error">{{ form.errors.password_confirmation }}</div>
            </div>

            <div style="margin-top: 24px;">
                <button
                    type="submit"
                    class="btn btn-primary"
                    style="width: 100%; justify-content: center;"
                    :disabled="form.processing"
                >
                    {{ form.processing ? t('Creating account…') : t('Create account') }}
                </button>
            </div>

            <p class="text-muted-sm" style="margin-top: 16px; text-align: center;">
                <Link :href="route('login')" class="link-id">{{ t('Already registered? Sign in') }}</Link>
            </p>
        </form>
    </GuestLayout>
</template>
