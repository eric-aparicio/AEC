<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { t } from '@/i18n.js';

defineProps({
    status: {
        type: String,
    },
});

const form = useForm({
    email: '',
});

const submit = () => {
    form.post(route('password.email'));
};
</script>

<template>
    <GuestLayout>
        <Head :title="t('Forgot password')" />

        <div v-if="status" class="flash flash-success" style="margin-bottom: 20px;">
            <span>{{ status }}</span>
        </div>

        <form @submit.prevent="submit" class="auth-form">
            <h2 class="form-title" style="margin-bottom: 8px; font-size: 20px; font-weight: 600;">{{ t('Forgot password') }}</h2>
            <p class="text-muted-sm" style="margin-bottom: 20px;">
                {{ t('Enter your e-mail address and we will send you a link to choose a new password.') }}
            </p>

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

            <div style="margin-top: 24px;">
                <button
                    type="submit"
                    class="btn btn-primary"
                    style="width: 100%; justify-content: center;"
                    :disabled="form.processing"
                >
                    {{ t('E-mail password reset link') }}
                </button>
            </div>

            <p class="text-muted-sm" style="margin-top: 16px; text-align: center;">
                <Link :href="route('login')" class="link-id">{{ t('Back to sign in') }}</Link>
            </p>
        </form>
    </GuestLayout>
</template>
