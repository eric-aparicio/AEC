<script setup>
import { Link } from '@inertiajs/vue3';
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
        <h1 class="auth-title">Access Exception Control</h1>
        <p class="auth-subtitle">Enterprise Security & Compliance Platform</p>
      </div>

      <div class="auth-card">
        <slot />
      </div>
      
      <div class="auth-footer text-xs text-muted">
        &copy; {{ new Date().getFullYear() }} AEC Security Systems. All rights reserved.
      </div>
    </div>
  </div>
</template>
