<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { t } from '@/i18n.js';

const props = defineProps({
    email: {
        type: String,
        required: true,
    },
    token: {
        type: String,
        required: true,
    },
});

const form = useForm({
    token: props.token,
    email: props.email,
    password: '',
    password_confirmation: '',
});

const submit = () => {
    form.post(route('password.store'), {
        onFinish: () => form.reset('password', 'password_confirmation'),
    });
};
</script>

<template>
    <GuestLayout>
        <Head :title="t('Reset password')" />

        <form @submit.prevent="submit" class="auth-form">
            <h2 class="form-title" style="margin-bottom: 24px; font-size: 20px; font-weight: 600;">{{ t('Reset password') }}</h2>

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
                />
                <div v-if="form.errors.email" class="field-error">{{ form.errors.email }}</div>
            </div>

            <div class="form-group mt-4">
                <label for="password" class="form-label">{{ t('New password') }}</label>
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
                    {{ t('Reset password') }}
                </button>
            </div>
        </form>
    </GuestLayout>
</template>
