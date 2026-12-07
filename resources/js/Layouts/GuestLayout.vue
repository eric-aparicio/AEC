<script setup>
import { router, usePage } from '@inertiajs/vue3';
import { t } from '@/i18n.js';

const page = usePage();
const setLocale = (locale) => router.post(route('locale.update'), { locale }, { preserveScroll: true });
</script>

<template>
  <div class="auth-layout dark">
    <div class="auth-bg-shapes">
      <div class="shape shape-1"></div>
      <div class="shape shape-2"></div>
      <div class="shape shape-3"></div>
    </div>
    
    <div class="auth-container">
      <div class="auth-brand">
        <div class="logo-mark logo-lg">AEC</div>
        <h1 class="auth-title">{{ t('Access Exception Control') }}</h1>
        <p class="auth-subtitle">{{ t('Enterprise Security & Compliance Platform') }}</p>
      </div>

      <div class="auth-card">
        <slot />
      </div>
      
      <div class="auth-footer text-xs text-muted">
        <div class="locale-switch">
          <button v-for="(label, code) in page.props.locales" :key="code" type="button"
                  :class="{ active: page.props.locale === code }" @click="setLocale(code)">{{ label }}</button>
        </div>
        &copy; {{ new Date().getFullYear() }} AEC Security Systems. {{ t('All rights reserved.') }}
      </div>
    </div>
  </div>
</template>
