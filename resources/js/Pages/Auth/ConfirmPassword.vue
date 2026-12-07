<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { t } from '@/i18n.js';

const form = useForm({
    password: '',
});

const submit = () => {
    form.post(route('password.confirm'), {
        onFinish: () => form.reset(),
    });
};
</script>

<template>
    <GuestLayout>
        <Head :title="t('Confirm password')" />

        <form @submit.prevent="submit" class="auth-form">
            <h2 class="form-title" style="margin-bottom: 8px; font-size: 20px; font-weight: 600;">{{ t('Confirm password') }}</h2>
            <p class="text-muted-sm" style="margin-bottom: 20px;">
                {{ t('This is a secure area of the application. Please confirm your password before continuing.') }}
            </p>

            <div class="form-group">
                <label for="password" class="form-label">{{ t('Password') }}</label>
                <input
                    id="password"
                    type="password"
                    class="form-input"
                    v-model="form.password"
                    required
                    autocomplete="current-password"
                    autofocus
                    placeholder="••••••••"
                />
                <div v-if="form.errors.password" class="field-error">{{ form.errors.password }}</div>
            </div>

            <div style="margin-top: 24px;">
                <button
                    type="submit"
                    class="btn btn-primary"
                    style="width: 100%; justify-content: center;"
                    :disabled="form.processing"
                >
                    {{ t('Confirm') }}
                </button>
            </div>
        </form>
    </GuestLayout>
</template>
