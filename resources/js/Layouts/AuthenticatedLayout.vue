<template>
  <div class="app-shell dark">
    <!-- App Background Shapes -->
    <div class="app-bg-shapes">
      <div class="shape shape-1"></div>
      <div class="shape shape-2"></div>
      <div class="shape shape-3"></div>
    </div>

    <!-- Mobile bar (small screens only) -->
    <div class="mobile-bar">
      <button class="hamburger" @click="navOpen = true" :aria-label="t('Open menu')" :aria-expanded="navOpen">
        <span></span><span></span><span></span>
      </button>
      <div class="logo-mark">AEC</div>
      <span class="mobile-bar-title">{{ t('Access Exception Control') }}</span>
    </div>
    <div class="nav-backdrop" v-if="navOpen" @click="navOpen = false"></div>

    <!-- Sidebar -->
    <aside class="sidebar" :class="{ 'sidebar-open': navOpen }">
      <div class="sidebar-logo">
        <div class="logo-mark">AEC</div>
        <span class="logo-text">{{ logoLines[0] }}<br>{{ logoLines[1] }}</span>
      </div>

      <nav class="sidebar-nav">
        <NavItem :href="route('dashboard')" :active="isActive('dashboard')" icon="grid">
          {{ t('Dashboard') }}
        </NavItem>
        <NavItem :href="route('exceptions.index')" :active="isActive('exceptions')" icon="shield-alert">
          {{ t('Exceptions') }}
        </NavItem>
        <NavItem
          v-if="canApprove"
          :href="route('approvals.index')"
          :active="isActive('approvals')"
          icon="check-circle"
        >
          {{ t('Approvals') }}
          <template #badge v-if="approvalsCount > 0">
            <span class="badge-count urgent">{{ approvalsCount }}</span>
          </template>
        </NavItem>
        <NavItem
          v-if="canAudit"
          :href="route('audit.index')"
          :active="isActive('audit')"
          icon="file-search"
        >
          {{ t('Audit Log') }}
        </NavItem>
        <NavItem
          v-if="user?.role === 'platform_admin'"
          :href="route('platform.tenants.index')"
          :active="isActive('platform')"
          icon="settings"
        >
          {{ t('Platform') }}
        </NavItem>
        <NavItem
          v-if="user?.role === 'tenant_admin'"
          :href="route('admin.users.index')"
          :active="isActive('admin')"
          icon="settings"
        >
          {{ t('Administration') }}
        </NavItem>
        <NavItem :href="route('profile.edit')" :active="isActive('profile')" icon="user">
          {{ t('Profile') }}
        </NavItem>
      </nav>

      <div class="sidebar-footer">
        <div class="user-chip">
          <div class="user-avatar">{{ userInitials }}</div>
          <div class="user-info">
            <span class="user-name">{{ $page.props.auth.user.name }}</span>
            <span class="user-role">{{ formatRole($page.props.auth.user.role) }}</span>
          </div>
        </div>
        <div class="sidebar-footer-actions">
          <button class="theme-toggle" @click="toggleDark" :title="isDark ? t('Light mode') : t('Dark mode')">
            <span v-if="isDark">☀</span>
            <span v-else>☾</span>
          </button>
          <form :action="route('logout')" method="POST">
            <input type="hidden" name="_token" :value="csrfToken" />
            <button type="submit" class="logout-btn" :title="t('Sign out')">⏻</button>
          </form>
        </div>
      </div>
    </aside>

    <!-- Main content -->
    <main class="main-content">
      <header class="topbar" v-if="$slots.header">
        <slot name="header" />
      </header>

      <!-- Flash messages (auto-dismiss) -->
      <transition name="flash-slide">
        <div class="flash-container" v-if="flashSuccess">
          <div class="flash flash-success">
            <span>{{ flashSuccess }}</span>
            <button class="flash-close" @click="flashSuccess = null">×</button>
          </div>
        </div>
      </transition>
      <transition name="flash-slide">
        <div class="flash-container" v-if="flashError">
          <div class="flash flash-error">
            <span>{{ flashError }}</span>
            <button class="flash-close" @click="flashError = null">×</button>
          </div>
        </div>
      </transition>

      <div class="page-content">
        <slot />
      </div>
    </main>
  </div>
</template>

<script setup>
import { ref, computed, watch } from 'vue'
import { usePage } from '@inertiajs/vue3'
import NavItem from '@/Components/NavItem.vue'
import { t } from '@/i18n.js'

const page   = usePage()
const navOpen = ref(false)
// Close the mobile menu after navigating
watch(() => page.url, () => { navOpen.value = false })
const isDark = ref(localStorage.getItem('aec-dark') === 'true')

const toggleDark = () => {
  isDark.value = !isDark.value
  localStorage.setItem('aec-dark', isDark.value)
}

const csrfToken  = computed(() => document.querySelector('meta[name="csrf-token"]')?.content)
const user       = computed(() => page.props.auth?.user)
const canApprove = computed(() => ['manager', 'security_reviewer', 'asset_owner', 'tenant_admin'].includes(user.value?.role))
const canAudit   = computed(() => ['auditor', 'security_reviewer', 'tenant_admin', 'platform_admin'].includes(user.value?.role))

const userInitials = computed(() => {
  const name = user.value?.name ?? ''
  return name.split(' ').map(n => n[0]).slice(0, 2).join('').toUpperCase()
})

// Two-line sidebar logo; translators put a '|' where the line breaks
const logoLines = computed(() => t('Access Exception|Control').split('|'))

const approvalsCount = computed(() => page.props.approvalsCount ?? 0)

const isActive = (name) => page.url.startsWith('/' + name)

const formatRole = (role) => {
  const map = {
    requester:          t('Requester'),
    manager:            t('Manager'),
    security_reviewer:  t('Security Reviewer'),
    asset_owner:        t('Asset Owner'),
    auditor:            t('Auditor'),
    tenant_admin:       t('Tenant Admin'),
    platform_admin:     t('Platform Admin'),
  }
  return map[role] ?? role
}

// Flash messages with auto-dismiss
const flashSuccess = ref(page.props.flash?.success ?? null)
const flashError   = ref(page.props.flash?.error ?? null)

watch(() => page.props.flash, (flash) => {
  if (flash?.success) {
    flashSuccess.value = flash.success
    setTimeout(() => { flashSuccess.value = null }, 5000)
  }
  if (flash?.error) {
    flashError.value = flash.error
    setTimeout(() => { flashError.value = null }, 7000)
  }
}, { immediate: true })
</script>
