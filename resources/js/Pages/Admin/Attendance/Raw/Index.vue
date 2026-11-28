<template>
  <div>
    <!-- Header -->
    <div class="flex items-center justify-between mb-6">
      <div>
        <h1 class="text-2xl font-bold text-(--text-main)">Raw Kehadiran</h1>
        <p class="text-sm text-(--text-muted) mt-1">
          Scanlog mentah per karyawan per hari (read-only).
        </p>
      </div>
      <BaseButton
        variant="secondary"
        :disabled="!selectedPeriod"
        :loading="isExporting"
        @click="handleExport"
      >
        <template #icon-left>
          <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
            <polyline points="7 10 12 15 17 10"/>
            <line x1="12" y1="15" x2="12" y2="3"/>
          </svg>
        </template>
        Export Excel
      </BaseButton>
    </div>

    <!-- Filter Bar -->
    <div class="bg-(--bg-card) border border-(--border-soft) rounded-xl shadow-sm p-4 mb-6">
      <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <!-- Periode -->
        <div>
          <label class="block text-xs font-medium text-(--text-muted) mb-1">Periode Payroll</label>
          <select v-model="selectedPeriod" @change="fetchRows()"
            class="w-full px-3 py-2 border border-(--border-soft) rounded-lg bg-(--bg-card) text-(--text-main) text-sm">
            <option value="">— Pilih Periode —</option>
            <option v-for="p in payPeriods" :key="p.id" :value="p.id">
              {{ p.name }} ({{ fmtDate(p.start_date) }} — {{ fmtDate(p.end_date) }})
            </option>
          </select>
        </div>

        <!-- Search -->
        <div>
          <label class="block text-xs font-medium text-(--text-muted) mb-1">Cari Nama/NIP</label>
          <div class="relative">
            <svg class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-(--text-soft)" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
            <input v-model="filterSearch" type="text" placeholder="Nama atau NIP..."
              class="w-full pl-9 pr-3 py-2 border border-(--border-soft) rounded-lg bg-(--bg-card) text-(--text-main) text-sm"
              @keyup.enter="fetchRows()" />
          </div>
        </div>

        <!-- Actions -->
        <div class="flex items-end gap-2">
          <BaseButton variant="ghost" size="sm" @click="fetchRows()">Filter</BaseButton>
          <BaseButton v-if="filterSearch" variant="secondary" size="sm" @click="resetFilter">Reset</BaseButton>
        </div>
      </div>
    </div>

    <!-- Table -->
    <div class="overflow-x-auto bg-(--bg-card) border border-(--border-soft) rounded-xl shadow-sm">
      <table class="w-full text-sm">
        <thead>
          <tr class="border-b border-(--border-soft) bg-(--bg-elevated)">
            <th class="px-4 py-3 text-left text-xs font-medium text-(--text-muted) uppercase">NIP</th>
            <th class="px-4 py-3 text-left text-xs font-medium text-(--text-muted) uppercase">Nama</th>
            <th class="px-4 py-3 text-center text-xs font-medium text-(--text-muted) uppercase">Tanggal</th>
            <th class="px-4 py-3 text-center text-xs font-medium text-(--text-muted) uppercase">Scan 1</th>
            <th class="px-4 py-3 text-center text-xs font-medium text-(--text-muted) uppercase">Scan 2</th>
            <th class="px-4 py-3 text-center text-xs font-medium text-(--text-muted) uppercase">Scan 3</th>
            <th class="px-4 py-3 text-center text-xs font-medium text-(--text-muted) uppercase">Scan 4</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="(r, idx) in rows" :key="`${r.pin}-${r.date}-${idx}`" class="border-b border-(--border-soft) hover:bg-(--bg-elevated)/50">
            <td class="px-4 py-3 whitespace-nowrap text-(--text-main)">{{ r.nip }}</td>
            <td class="px-4 py-3 whitespace-nowrap">
              <div class="font-medium text-(--text-main)">{{ r.name }}</div>
              <div v-if="r.department" class="text-xs text-(--text-muted)">{{ r.department }}</div>
            </td>
            <td class="px-4 py-3 text-center whitespace-nowrap text-(--text-main)">{{ fmtDate(r.date) }}</td>
            <td v-for="i in 4" :key="i" class="px-4 py-3 text-center whitespace-nowrap">
              <span :class="r.scans[i - 1] ? 'text-(--text-main) font-medium' : 'text-(--text-soft)'">
                {{ r.scans[i - 1] || '—' }}
              </span>
            </td>
          </tr>
          <tr v-if="rows.length === 0 && !isLoading">
            <td colspan="7" class="px-4 py-12 text-center text-(--text-muted)">
              <div v-if="!selectedPeriod">Silakan pilih periode untuk melihat data.</div>
              <div v-else>Belum ada scanlog untuk periode ini.</div>
            </td>
          </tr>
          <tr v-if="isLoading">
            <td colspan="7" class="px-4 py-12 text-center text-(--text-muted)">Memuat data...</td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- Pagination -->
    <div class="mt-4 text-sm text-(--text-muted) text-center" v-if="pagination.last_page > 1">
      <div class="flex items-center justify-center gap-2">
        <button :disabled="pagination.current_page <= 1" @click="fetchRows(pagination.current_page - 1)"
          class="px-3 py-1 border rounded disabled:opacity-30">&larr;</button>
        <span>Hlm {{ pagination.current_page }}/{{ pagination.last_page }}</span>
        <button :disabled="pagination.current_page >= pagination.last_page" @click="fetchRows(pagination.current_page + 1)"
          class="px-3 py-1 border rounded disabled:opacity-30">&rarr;</button>
      </div>
    </div>
    <div class="mt-2 text-xs text-(--text-muted) text-center" v-if="pagination.total > 0">
      Total: {{ pagination.total }} data
    </div>
  </div>
</template>

<script setup>
import { ref, onMounted } from 'vue'
import BaseButton from '../../../../Components/BaseButton.vue'
import { useApi } from '../../../../composables/useApi'
import { filenameFromContentDisposition } from '../../../../utils/contentDisposition'

const { get } = useApi()

// ── State ──
const isLoading = ref(false)
const isExporting = ref(false)
const payPeriods = ref([])
const rows = ref([])
const pagination = ref({ current_page: 1, last_page: 1, total: 0 })
const selectedPeriod = ref('')
const filterSearch = ref('')
const perPage = ref(100)

// ── Init ──
onMounted(async () => {
  await fetchPayPeriods()
})

async function fetchPayPeriods() {
  try {
    const res = await get('/api/v1/payroll/periods')
    payPeriods.value = res.data || []
    if (payPeriods.value.length && !selectedPeriod.value) {
      selectedPeriod.value = payPeriods.value[0].id
      fetchRows()
    }
  } catch (e) { console.error(e) }
}

// ── Fetch Rows ──
async function fetchRows(page = 1) {
  if (!selectedPeriod.value) {
    rows.value = []
    pagination.value = { current_page: 1, last_page: 1, total: 0 }
    return
  }

  isLoading.value = true
  try {
    const params = new URLSearchParams({
      period_id: selectedPeriod.value,
      per_page: String(perPage.value),
      page: String(page),
    })
    if (filterSearch.value) params.set('search', filterSearch.value)

    const res = await get(`/api/v1/attendance/raw?${params}`)
    rows.value = res.data || []
    pagination.value = {
      current_page: res.current_page || 1,
      last_page: res.last_page || 1,
      total: res.total || 0,
    }
  } catch (e) { console.error(e) }
  finally { isLoading.value = false }
}

function resetFilter() {
  filterSearch.value = ''
  fetchRows()
}

// ── Export ──
async function handleExport() {
  if (!selectedPeriod.value) return

  isExporting.value = true
  try {
    const token = localStorage.getItem('token')
    const params = new URLSearchParams({ period_id: selectedPeriod.value })
    if (filterSearch.value) params.set('search', filterSearch.value)

    const response = await fetch(`/api/v1/attendance/raw/export?${params}`, {
      headers: { 'Authorization': `Bearer ${token}` },
    })

    if (!response.ok) throw new Error('Gagal export')

    const disposition = response.headers.get('content-disposition') || ''
    const filename = filenameFromContentDisposition(disposition, 'Raw Kehadiran.xlsx')

    const blob = await response.blob()
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.setAttribute('download', filename)
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)
    URL.revokeObjectURL(url)
  } catch (e) {
    alert('Gagal export Excel: ' + e.message)
  }
  finally { isExporting.value = false }
}

// ── Helpers ──
function fmtDate(value) {
  if (!value) return '-'
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return value
  const d = String(date.getDate()).padStart(2, '0')
  const m = String(date.getMonth() + 1).padStart(2, '0')
  return `${d}-${m}-${date.getFullYear()}`
}
</script>
