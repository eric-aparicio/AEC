<template>
  <div class="app-shell" :class="{ 'dark': isDark }">
    <!-- Sidebar -->
    <aside class="sidebar">
      <div class="sidebar-logo">
        <div class="logo-mark">AEC</div>
        <span class="logo-text">Access Exception<br>Control</span>
      </div>

      <nav class="sidebar-nav">
        <NavItem :href="route('dashboard')" :active="isActive('dashboard')" icon="grid">
          Dashboard
        </NavItem>
        <NavItem :href="route('exceptions.index')" :active="isActive('exceptions')" icon="shield-alert">
          Exceptions
          <template #badge v-if="pendingCount > 0">
            <span class="badge-count">{{ pendingCount }}</span>
          </template>
        </NavItem>
        <NavItem
          v-if="canApprove"
          :href="route('approvals.index')"
          :active="isActive('approvals')"
          icon="check-circle"
        >
          Approvals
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
          Audit Log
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
        <button class="theme-toggle" @click="toggleDark" :title="isDark ? 'Light mode' : 'Dark mode'">
          <span v-if="isDark">☀</span>
          <span v-else>☾</span>
        </button>
      </div>
    </aside>

    <!-- Main content -->
    <main class="main-content">
      <header class="topbar" v-if="$slots.header">
        <slot name="header" />
      </header>

      <!-- Flash messages -->
      <div class="flash-container" v-if="$page.props.flash?.success">
        <div class="flash flash-success">{{ $page.props.flash.success }}</div>
      </div>
      <div class="flash-container" v-if="$page.props.flash?.error">
        <div class="flash flash-error">{{ $page.props.flash.error }}</div>
      </div>

      <div class="page-content">
        <slot />
      </div>
    </main>
  </div>
</template>

<script setup>
import { ref, computed } from 'vue'
import { usePage } from '@inertiajs/vue3'
import NavItem from '@/Components/NavItem.vue'

const page   = usePage()
const isDark = ref(localStorage.getItem('aec-dark') === 'true')

const toggleDark = () => {
  isDark.value = !isDark.value
  localStorage.setItem('aec-dark', isDark.value)
}

const user       = computed(() => page.props.auth?.user)
const canApprove = computed(() => ['manager', 'security_reviewer', 'asset_owner', 'tenant_admin'].includes(user.value?.role))
const canAudit   = computed(() => ['auditor', 'security_reviewer', 'tenant_admin', 'platform_admin'].includes(user.value?.role))

const userInitials = computed(() => {
  const name = user.value?.name ?? ''
  return name.split(' ').map(n => n[0]).slice(0, 2).join('').toUpperCase()
})

const pendingCount   = computed(() => 0) // would come from props
const approvalsCount = computed(() => 0)

const isActive = (name) => page.url.startsWith('/' + name)

const formatRole = (role) => {
  const map = {
    requester:          'Requester',
    manager:            'Manager',
    security_reviewer:  'Security Reviewer',
    asset_owner:        'Asset Owner',
    auditor:            'Auditor',
    tenant_admin:       'Tenant Admin',
    platform_admin:     'Platform Admin',
  }
  return map[role] ?? role
}
</script>
