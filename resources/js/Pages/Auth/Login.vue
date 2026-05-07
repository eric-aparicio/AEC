<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';

defineProps({
    canResetPassword: { type: Boolean },
    status:           { type: String },
});

const form = useForm({
    email: '',
    password: '',
    remember: false,
});

const submit = () => {
    form.post(route('login'), {
        onFinish: () => form.reset('password'),
    });
};
</script>

<template>
    <GuestLayout>
        <Head title="Log in" />

        <div v-if="status" class="flash flash-success" style="margin-bottom: 20px;">
            <span>{{ status }}</span>
        </div>

        <form @submit.prevent="submit" class="auth-form">
            <h2 class="form-title" style="margin-bottom: 24px; font-size: 20px; font-weight: 600;">Sign In</h2>
            
            <div class="form-group">
                <label for="email" class="form-label">Email Address</label>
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
                    <label for="password" class="form-label">Password</label>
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
                    Remember me
                </label>
                
                <Link
                    v-if="canResetPassword"
                    :href="route('password.request')"
                    class="link-id"
                    style="font-size: 13px;"
                >
                    Forgot password?
                </Link>
            </div>

            <div class="mt-4" style="margin-top: 24px;">
                <button
                    type="submit"
                    class="btn btn-primary"
                    style="width: 100%; justify-content: center;"
                    :disabled="form.processing"
                >
                    {{ form.processing ? 'Authenticating...' : 'Sign In to AEC' }}
                </button>
            </div>
            
            <!-- Demo Helper (Local only) -->
            <div class="demo-credentials mt-4" style="margin-top: 32px; padding-top: 16px; border-top: 1px solid var(--border-subtle);">
                <p class="text-xs text-muted" style="margin-bottom: 8px;">Demo Accounts (Password: password)</p>
                <div class="demo-badges" style="display: flex; gap: 6px; flex-wrap: wrap;">
                    <button type="button" class="badge badge-env" style="cursor: pointer; border: none; background: var(--bg-hover);" @click="form.email='requester@acme.local'">Requester</button>
                    <button type="button" class="badge badge-env" style="cursor: pointer; border: none; background: var(--bg-hover);" @click="form.email='manager@acme.local'">Manager</button>
                    <button type="button" class="badge badge-env" style="cursor: pointer; border: none; background: var(--bg-hover);" @click="form.email='security@acme.local'">Security</button>
                </div>
            </div>
        </form>
    </GuestLayout>
</template>
