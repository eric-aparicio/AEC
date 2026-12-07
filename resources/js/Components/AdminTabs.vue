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
import { Link } from '@inertiajs/vue3'

const tabs = [
  { label: 'Users',          route: 'admin.users.index',          prefix: '/admin/users' },
  { label: 'Assets',         route: 'admin.assets.index',         prefix: '/admin/assets' },
  { label: 'Vendors',        route: 'admin.vendors.index',        prefix: '/admin/vendors' },
  { label: 'Business Units', route: 'admin.business-units.index', prefix: '/admin/business-units' },
  { label: 'Approval Rules', route: 'admin.rules.index',          prefix: '/admin/rules' },
  { label: 'Organization',   route: 'admin.organization.edit',    prefix: '/admin/organization' },
]
</script>
