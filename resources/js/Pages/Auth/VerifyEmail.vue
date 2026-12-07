<script setup>
import { computed } from 'vue';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { t } from '@/i18n.js';

const props = defineProps({
    status: {
        type: String,
    },
});

const form = useForm({});

const submit = () => {
    form.post(route('verification.send'));
};

const verificationLinkSent = computed(
    () => props.status === 'verification-link-sent',
);
</script>

<template>
    <GuestLayout>
        <Head :title="t('E-mail verification')" />

        <div v-if="verificationLinkSent" class="flash flash-success" style="margin-bottom: 20px;">
            <span>{{ t('A new verification link has been sent to the e-mail address you provided during registration.') }}</span>
        </div>

        <form @submit.prevent="submit" class="auth-form">
            <h2 class="form-title" style="margin-bottom: 8px; font-size: 20px; font-weight: 600;">{{ t('Verify your e-mail address') }}</h2>
            <p class="text-muted-sm" style="margin-bottom: 20px;">
                {{ t("Thanks for signing up! Before getting started, please verify your e-mail address by clicking the link we just sent you. If you didn't receive the e-mail, we will gladly send you another.") }}
            </p>

            <button
                type="submit"
                class="btn btn-primary"
                style="width: 100%; justify-content: center;"
                :disabled="form.processing"
            >
                {{ t('Resend verification e-mail') }}
            </button>

            <p class="text-muted-sm" style="margin-top: 16px; text-align: center;">
                <Link :href="route('logout')" method="post" as="button" class="link-id">{{ t('Log out') }}</Link>
            </p>
        </form>
    </GuestLayout>
</template>
