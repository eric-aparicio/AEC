<template>
  <AuthenticatedLayout>
    <template #header>
      <h1 class="page-title">{{ resource.startsWith('platform.') ? 'Platform' : 'Administration' }} · {{ title }}</h1>
      <div class="topbar-actions">
        <button v-if="canCreate" class="btn btn-primary" @click="openCreate">+ New {{ singular }}</button>
      </div>
    </template>

    <AdminTabs v-if="resource.startsWith('admin.')" />

    <div class="results-summary">{{ rows.length }} {{ title.toLowerCase() }}</div>

    <div class="table-container">
      <table class="data-table">
        <thead>
          <tr>
            <th v-for="col in columns" :key="col.key">{{ col.label }}</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in rows" :key="row.id">
            <td v-for="col in columns" :key="col.key">
              <span v-if="col.type === 'bool'" :class="row.display[col.key] ? 'badge-met' : 'badge-unmet'">
                {{ row.display[col.key] ? 'Yes' : 'No' }}
              </span>
              <span v-else-if="col.type === 'badge' && row.display[col.key]" class="badge badge-env">{{ row.display[col.key] }}</span>
              <span v-else>{{ row.display[col.key] ?? '—' }}</span>
            </td>
            <td class="text-right">
              <button class="btn btn-xs btn-ghost" @click="openEdit(row)">Edit</button>
            </td>
          </tr>
          <tr v-if="rows.length === 0">
            <td :colspan="columns.length + 1" class="empty-state">No {{ title.toLowerCase() }} yet.</td>
          </tr>
        </tbody>
      </table>
    </div>

    <Modal :show="showModal" @close="showModal = false">
      <template #title>{{ editing ? 'Edit' : 'New' }} {{ singular }}</template>
      <form @submit.prevent="save">
        <div v-for="field in fields" :key="field.key" class="form-group">
          <label v-if="field.type === 'checkbox'" class="form-label">
            <input type="checkbox" v-model="form[field.key]" /> {{ field.label }}
          </label>
          <template v-else>
            <label class="form-label" :for="'f-' + field.key">
              {{ field.label }} <span v-if="field.required" class="required">*</span>
            </label>
            <select v-if="field.type === 'select'" :id="'f-' + field.key" v-model="form[field.key]" class="form-select" :required="field.required">
              <option :value="null">{{ field.required ? 'Select…' : '— None —' }}</option>
              <option v-for="opt in field.options" :key="opt.value" :value="opt.value">{{ opt.label }}</option>
            </select>
            <textarea v-else-if="field.type === 'textarea'" :id="'f-' + field.key" v-model="form[field.key]" rows="3" class="form-textarea" />
            <input
              v-else
              :id="'f-' + field.key"
              v-model="form[field.key]"
              :type="field.type"
              class="form-input"
              :required="field.required"
              :autocomplete="field.type === 'password' ? 'new-password' : 'off'"
            />
          </template>
          <div v-if="field.help" class="field-hint">{{ field.help }}</div>
          <div v-if="form.errors[field.key]" class="field-error">{{ form.errors[field.key] }}</div>
        </div>
        <div class="modal-actions">
          <button type="button" class="btn btn-ghost" @click="showModal = false">Cancel</button>
          <button type="submit" class="btn btn-primary" :disabled="form.processing">
            {{ form.processing ? 'Saving…' : 'Save' }}
          </button>
        </div>
      </form>
    </Modal>
  </AuthenticatedLayout>
</template>

<script setup>
import { ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import AdminTabs from '@/Components/AdminTabs.vue'
import Modal from '@/Components/Modal.vue'

const props = defineProps({
  title:    { type: String, required: true },
  singular: { type: String, required: true },
  resource: { type: String, required: true },
  columns:  { type: Array, required: true },
  fields:   { type: Array, required: true },
  rows:     { type: Array, default: () => [] },
  canCreate:{ type: Boolean, default: true },
})

const blank = () => Object.fromEntries(props.fields.map(f => [f.key, f.type === 'checkbox' ? true : (f.type === 'select' ? null : '')]))

const showModal = ref(false)
const editing   = ref(null)
const form      = useForm(blank())

const openCreate = () => {
  editing.value = null
  form.defaults(blank()).reset()
  form.clearErrors()
  showModal.value = true
}

const openEdit = (row) => {
  editing.value = row
  form.defaults({ ...blank(), ...row.values }).reset()
  form.clearErrors()
  showModal.value = true
}

const save = () => {
  const options = { preserveScroll: true, onSuccess: () => { showModal.value = false } }
  if (editing.value) {
    form.put(route(`${props.resource}.update`, editing.value.id), options)
  } else {
    form.post(route(`${props.resource}.store`), options)
  }
}
</script>
