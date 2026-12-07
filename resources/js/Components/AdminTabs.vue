<template>
  <div class="filter-bar admin-tabs">
    <Link
      v-for="tab in tabs"
      :key="tab.route"
      :href="route(tab.route)"
      class="btn btn-sm"
      :class="$page.url.startsWith(tab.prefix) ? 'btn-primary' : 'btn-secondary'"
    >{{ tab.label }}</Link>
  </div>
</template>

<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { t } from '@/i18n.js'

const tabs = computed(() => [
  { label: t('Users'),          route: 'admin.users.index',          prefix: '/admin/users' },
  { label: t('Assets'),         route: 'admin.assets.index',         prefix: '/admin/assets' },
  { label: t('Vendors'),        route: 'admin.vendors.index',        prefix: '/admin/vendors' },
  { label: t('Business Units'), route: 'admin.business-units.index', prefix: '/admin/business-units' },
  { label: t('Approval Rules'), route: 'admin.rules.index',          prefix: '/admin/rules' },
  { label: t('Organization'),   route: 'admin.organization.edit',    prefix: '/admin/organization' },
])
</script>
