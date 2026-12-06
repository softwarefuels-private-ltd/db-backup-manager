<template>
  <div class="space-y-6">
    <!-- Page Header -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
      <div>
        <div class="flex flex-wrap items-center gap-2.5">
          <h2 class="text-2xl font-bold tracking-tight text-slate-900 dark:text-slate-100">
            Azure Storage Access Admin
          </h2>
          <span
            :class="[
              'px-2.5 py-0.5 rounded-full text-xs font-semibold border inline-flex items-center gap-1.5',
              store.account.simulate
                ? 'bg-amber-500/10 text-amber-700 dark:text-amber-300 border-amber-500/20'
                : 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 border-emerald-500/20',
            ]"
          >
            <span
              class="w-1.5 h-1.5 rounded-full"
              :class="store.account.simulate ? 'bg-amber-500' : 'bg-emerald-500'"
            />
            <span>{{ store.account.simulate ? 'Sandbox Mode' : 'Live Azure Mode' }}</span>
          </span>
        </div>
        <p class="text-sm text-slate-500 dark:text-slate-400 mt-1">
          Create public or private Azure Blob containers and issue container-scoped SAS credentials with granular read/write permissions.
        </p>
      </div>

      <div class="flex flex-wrap items-center gap-2.5">
        <button
          type="button"
          class="px-3 py-2 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 dark:bg-slate-800 dark:hover:bg-slate-700 dark:text-slate-200 text-xs font-semibold transition-colors inline-flex items-center gap-1.5"
          @click="toggleMode"
        >
          <FlaskConical v-if="!store.account.simulate" class="w-3.5 h-3.5 text-amber-500" />
          <Cloud v-else class="w-3.5 h-3.5 text-emerald-500" />
          <span>{{ store.account.simulate ? 'Switch to Live Mode' : 'Enable Sandbox Mode' }}</span>
        </button>

        <button
          type="button"
          :disabled="store.testingConnection"
          class="px-3 py-2 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 dark:bg-slate-800 dark:hover:bg-slate-700 dark:text-slate-200 text-xs font-semibold transition-colors inline-flex items-center gap-1.5 disabled:opacity-50"
          @click="store.testConnection()"
        >
          <Activity class="w-3.5 h-3.5 text-teal-500" />
          <span>{{ store.testingConnection ? 'Testing...' : 'Test Connection' }}</span>
        </button>

        <button
          type="button"
          :disabled="store.syncing"
          class="px-3 py-2 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 dark:bg-slate-800 dark:hover:bg-slate-700 dark:text-slate-200 text-xs font-semibold transition-colors inline-flex items-center gap-1.5 disabled:opacity-50"
          @click="store.syncContainers()"
        >
          <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin': store.syncing }" />
          <span>{{ store.syncing ? 'Syncing...' : 'Sync Containers' }}</span>
        </button>

        <button
          type="button"
          class="px-3.5 py-2 bg-slate-900 hover:bg-slate-800 text-white dark:bg-slate-100 dark:hover:bg-white dark:text-slate-950 rounded-lg text-xs font-semibold transition-colors inline-flex items-center gap-1.5 shadow-xs"
          @click="openCreateContainerModal()"
        >
          <FolderPlus class="w-3.5 h-3.5" />
          <span>New Container</span>
        </button>

        <button
          type="button"
          :disabled="store.containers.length === 0"
          class="px-3.5 py-2 bg-teal-500 hover:bg-teal-600 text-white dark:text-slate-950 rounded-lg text-xs font-semibold transition-colors inline-flex items-center gap-1.5 shadow-sm disabled:opacity-50 disabled:cursor-not-allowed"
          @click="openIssueCredentialModal()"
        >
          <KeyRound class="w-3.5 h-3.5" />
          <span>Issue Credential</span>
        </button>
      </div>
    </div>

    <!-- Configured Environment Summary Card -->
    <div class="bg-white border border-slate-200 dark:bg-slate-900 dark:border-slate-800 rounded-xl p-4 shadow-xs">
      <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 flex-1 text-xs">
          <div>
            <span class="text-slate-500 dark:text-slate-400 block">Storage Account (AZURE_STORAGE_NAME)</span>
            <span class="font-mono font-semibold text-slate-900 dark:text-slate-100 mt-0.5 block">
              {{ store.account.account_name || 'Not configured' }}
            </span>
          </div>
          <div>
            <span class="text-slate-500 dark:text-slate-400 block">Account Key (AZURE_STORAGE_KEY)</span>
            <span class="font-mono font-semibold text-slate-900 dark:text-slate-100 mt-0.5 inline-flex items-center gap-1.5">
              <span>{{ store.account.masked_key || 'Not set' }}</span>
              <span
                v-if="store.account.has_account_key && !store.account.key_is_valid_base64"
                class="px-1.5 py-0.5 rounded bg-amber-500/10 text-amber-700 dark:text-amber-300 border border-amber-500/20 text-[10px]"
              >
                Placeholder Key
              </span>
            </span>
          </div>
          <div>
            <span class="text-slate-500 dark:text-slate-400 block">Default Container (AZURE_STORAGE_CONTAINER)</span>
            <span class="font-mono font-semibold text-slate-900 dark:text-slate-100 mt-0.5 block truncate">
              {{ store.account.default_container || '—' }}
            </span>
          </div>
          <div>
            <span class="text-slate-500 dark:text-slate-400 block">Blob Endpoint</span>
            <span class="font-mono text-slate-700 dark:text-slate-300 mt-0.5 block truncate" :title="store.account.base_url">
              {{ store.account.base_url || '—' }}
            </span>
          </div>
        </div>

        <button
          v-if="showDefaultContainerQuickImport"
          type="button"
          class="px-3 py-1.5 rounded-lg bg-teal-500/10 hover:bg-teal-500/20 text-teal-700 dark:text-teal-300 border border-teal-500/20 text-xs font-semibold transition-colors shrink-0 inline-flex items-center gap-1.5"
          @click="openCreateContainerModal(store.account.default_container)"
        >
          <Plus class="w-3.5 h-3.5" />
          <span>Register "{{ store.account.default_container }}"</span>
        </button>
      </div>
    </div>

    <!-- Status / Action Banner -->
    <div
      v-if="store.banner"
      role="status"
      aria-live="polite"
      :class="[
        'p-4 rounded-xl text-sm flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 border transition-all',
        store.banner.type === 'success'
          ? 'bg-emerald-500/10 border-emerald-500/20 text-emerald-700 dark:text-emerald-300'
          : store.banner.type === 'info'
          ? 'bg-sky-500/10 border-sky-500/20 text-sky-700 dark:text-sky-300'
          : 'bg-rose-500/10 border-rose-500/20 text-rose-700 dark:text-rose-300',
      ]"
    >
      <div class="flex items-start gap-2.5">
        <CheckCircle2 v-if="store.banner.type === 'success'" class="w-5 h-5 shrink-0 text-emerald-500 mt-0.5" />
        <Info v-else-if="store.banner.type === 'info'" class="w-5 h-5 shrink-0 text-sky-500 mt-0.5" />
        <AlertCircle v-else class="w-5 h-5 shrink-0 text-rose-500 mt-0.5" />
        <div>
          <p>{{ store.banner.message }}</p>
          <p v-if="store.banner.offerSandbox && !store.account.simulate" class="text-xs opacity-90 mt-1">
            Testing locally with fake/placeholder Azure keys? Switch to Sandbox Mode to test container creation and SAS credential generation without connecting to Azure.
          </p>
        </div>
      </div>

      <div class="flex items-center gap-2 shrink-0">
        <button
          v-if="store.banner.offerSandbox && !store.account.simulate"
          type="button"
          class="px-3 py-1.5 rounded-lg bg-amber-500 hover:bg-amber-600 text-white dark:text-slate-950 text-xs font-semibold transition-colors"
          @click="store.setSimulateMode(true)"
        >
          Switch to Sandbox Mode
        </button>
        <button
          type="button"
          aria-label="Dismiss notification"
          class="text-xs opacity-70 hover:opacity-100 p-1.5 rounded-md"
          @click="store.clearBanner()"
        >
          <X class="w-4 h-4" />
        </button>
      </div>
    </div>

    <!-- Stats Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-5">
      <div class="bg-white border border-slate-200 dark:bg-slate-900 dark:border-slate-800 rounded-xl p-5 space-y-1.5 shadow-xs">
        <div class="flex items-center justify-between text-slate-500 dark:text-slate-400">
          <span class="text-xs font-medium">Managed Containers</span>
          <Database class="w-4 h-4 text-blue-500" />
        </div>
        <p class="text-2xl font-bold text-slate-900 dark:text-slate-100">{{ store.stats.total_containers }}</p>
        <span class="text-[11px] text-slate-500 dark:text-slate-400 block">
          {{ store.stats.private_containers }} private • {{ store.stats.public_containers }} public
        </span>
        <span class="text-[11px] font-mono text-slate-500 dark:text-slate-400 block">
          {{ store.stats.total_blobs || 0 }} files • {{ formatBytes(store.stats.total_storage_bytes) }}
        </span>
      </div>

      <div class="bg-white border border-slate-200 dark:bg-slate-900 dark:border-slate-800 rounded-xl p-5 space-y-1.5 shadow-xs">
        <div class="flex items-center justify-between text-slate-500 dark:text-slate-400">
          <span class="text-xs font-medium">Active Scoped Credentials</span>
          <KeyRound class="w-4 h-4 text-teal-500" />
        </div>
        <p class="text-2xl font-bold text-slate-900 dark:text-slate-100">{{ store.stats.active_credentials }}</p>
        <span class="text-[11px] text-slate-500 dark:text-slate-400">Container-scoped SAS tokens</span>
      </div>

      <div class="bg-white border border-slate-200 dark:bg-slate-900 dark:border-slate-800 rounded-xl p-5 space-y-1.5 shadow-xs">
        <div class="flex items-center justify-between text-slate-500 dark:text-slate-400">
          <span class="text-xs font-medium">Policy-Backed Tokens</span>
          <ShieldCheck class="w-4 h-4 text-emerald-500" />
        </div>
        <p class="text-2xl font-bold text-slate-900 dark:text-slate-100">{{ store.stats.policy_backed_credentials }}</p>
        <span class="text-[11px] text-slate-500 dark:text-slate-400">Revocable via Stored Access Policy</span>
      </div>

      <div class="bg-white border border-slate-200 dark:bg-slate-900 dark:border-slate-800 rounded-xl p-5 space-y-1.5 shadow-xs">
        <div class="flex items-center justify-between text-slate-500 dark:text-slate-400">
          <span class="text-xs font-medium">Revoked / Expired</span>
          <ShieldOff class="w-4 h-4 text-rose-500" />
        </div>
        <p class="text-2xl font-bold text-slate-900 dark:text-slate-100">{{ store.stats.inactive_credentials }}</p>
        <span class="text-[11px] text-slate-500 dark:text-slate-400">Inactive audit records</span>
      </div>
    </div>

    <!-- Section Tabs -->
    <div class="border-b border-slate-200 dark:border-slate-800 flex items-center gap-6" role="tablist" aria-label="Azure Storage management sections">
      <button
        id="tab-containers"
        type="button"
        role="tab"
        :aria-selected="activeTab === 'containers'"
        aria-controls="panel-containers"
        :class="[
          'pb-3 text-sm font-semibold border-b-2 transition-colors inline-flex items-center gap-2',
          activeTab === 'containers'
            ? 'border-teal-500 text-teal-600 dark:text-teal-400'
            : 'border-transparent text-slate-500 hover:text-slate-800 dark:text-slate-400 dark:hover:text-slate-200',
        ]"
        @click="activeTab = 'containers'"
      >
        <Folder class="w-4 h-4" />
        <span>Containers ({{ store.containers.length }})</span>
      </button>

      <button
        id="tab-credentials"
        type="button"
        role="tab"
        :aria-selected="activeTab === 'credentials'"
        aria-controls="panel-credentials"
        :class="[
          'pb-3 text-sm font-semibold border-b-2 transition-colors inline-flex items-center gap-2',
          activeTab === 'credentials'
            ? 'border-teal-500 text-teal-600 dark:text-teal-400'
            : 'border-transparent text-slate-500 hover:text-slate-800 dark:text-slate-400 dark:hover:text-slate-200',
        ]"
        @click="activeTab = 'credentials'"
      >
        <KeyRound class="w-4 h-4" />
        <span>Scoped Credentials ({{ store.credentials.length }})</span>
      </button>
    </div>

    <!-- Containers Panel -->
    <section
      v-show="activeTab === 'containers'"
      id="panel-containers"
      role="tabpanel"
      aria-labelledby="tab-containers"
      class="space-y-4"
    >
      <div v-if="store.loading && store.containers.length === 0" class="py-12 text-center text-sm text-slate-500">
        Loading Azure containers...
      </div>

      <div
        v-else-if="store.containers.length === 0"
        class="py-12 px-6 text-center bg-white border border-slate-200 dark:bg-slate-900 dark:border-slate-800 rounded-xl space-y-3"
      >
        <Folder class="w-10 h-10 mx-auto text-slate-400" />
        <div>
          <h3 class="text-sm font-semibold text-slate-900 dark:text-slate-100">No Azure Containers Registered</h3>
          <p class="text-xs text-slate-500 dark:text-slate-400 mt-1 max-w-md mx-auto">
            Create a new public or private Azure container, or sync existing containers from your storage account.
          </p>
        </div>
        <div class="flex justify-center gap-2 pt-1">
          <button
            type="button"
            class="px-3.5 py-2 rounded-lg bg-teal-500 hover:bg-teal-600 text-white dark:text-slate-950 text-xs font-semibold transition-colors inline-flex items-center gap-1.5"
            @click="openCreateContainerModal(store.account.default_container || '')"
          >
            <FolderPlus class="w-3.5 h-3.5" />
            <span>Create Container</span>
          </button>
        </div>
      </div>

      <div v-else class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-5">
        <article
          v-for="container in store.containers"
          :key="container.id"
          class="bg-white border border-slate-200 dark:bg-slate-900 dark:border-slate-800 rounded-xl p-5 flex flex-col justify-between space-y-4 shadow-xs hover:border-slate-300 dark:hover:border-slate-700 transition-colors"
        >
          <div class="space-y-3">
            <div class="flex items-center justify-between gap-2">
              <span
                :class="[
                  'px-2.5 py-0.5 rounded-full text-[11px] font-semibold border inline-flex items-center gap-1.5',
                  accessBadgeClass(container.access_level),
                ]"
              >
                <Lock v-if="container.access_level === 'private'" class="w-3 h-3" />
                <Globe v-else class="w-3 h-3" />
                <span>{{ accessLabel(container.access_level) }}</span>
              </span>

              <span v-if="container.is_simulated" class="px-2 py-0.5 rounded text-[10px] font-mono bg-amber-500/10 text-amber-700 dark:text-amber-300 border border-amber-500/20">
                SANDBOX
              </span>
            </div>

            <div>
              <RouterLink
                :to="{ name: 'admin-azure-container-browser', params: { id: container.id } }"
                class="font-mono font-bold text-base text-slate-900 dark:text-slate-100 hover:text-teal-600 dark:hover:text-teal-400 truncate block transition-colors"
                :title="`Browse ${container.name}`"
              >
                {{ container.name }}
              </RouterLink>
              <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">
                Account: <span class="font-mono">{{ container.account_name }}</span> •
                {{ container.active_credentials_count || 0 }} active keys
              </p>
            </div>

            <!-- Storage Metrics Strip -->
            <div class="grid grid-cols-2 gap-2.5 p-2.5 rounded-lg bg-slate-50 dark:bg-slate-950/60 border border-slate-100 dark:border-slate-800">
              <div>
                <span class="text-[10px] uppercase tracking-wider text-slate-500 dark:text-slate-400 block">Files (Blobs)</span>
                <span class="text-sm font-bold text-slate-900 dark:text-slate-100 font-mono">
                  {{ container.blob_count ?? 0 }}
                </span>
              </div>
              <div>
                <span class="text-[10px] uppercase tracking-wider text-slate-500 dark:text-slate-400 block">Space Used</span>
                <span class="text-sm font-bold text-slate-900 dark:text-slate-100 font-mono">
                  {{ formatBytes(container.total_size_bytes) }}
                </span>
              </div>
            </div>

            <!-- Azure Container Properties -->
            <div class="flex flex-wrap items-center gap-1.5 text-[10px]">
              <span class="px-1.5 py-0.5 rounded bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300 font-mono">
                Lease: {{ container.lease_status || 'unlocked' }}
              </span>
              <span
                v-if="container.has_immutability_policy"
                class="px-1.5 py-0.5 rounded bg-purple-500/10 text-purple-700 dark:text-purple-300 border border-purple-500/20 font-medium"
              >
                Immutable
              </span>
              <span
                v-if="container.has_legal_hold"
                class="px-1.5 py-0.5 rounded bg-amber-500/10 text-amber-700 dark:text-amber-300 border border-amber-500/20 font-medium"
              >
                Legal Hold
              </span>
              <span
                v-if="container.default_encryption_scope"
                class="px-1.5 py-0.5 rounded bg-slate-100 dark:bg-slate-800 text-slate-500 dark:text-slate-400 font-mono truncate max-w-[180px]"
                :title="`Encryption scope: ${container.default_encryption_scope}`"
              >
                Enc: {{ container.default_encryption_scope }}
              </span>
            </div>

            <p class="text-[11px] text-slate-400 dark:text-slate-500">
              Stats updated: {{ formatDate(container.stats_synced_at || container.last_synced_at) }}
            </p>
          </div>

          <div class="pt-3 border-t border-slate-100 dark:border-slate-800 flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-center gap-1.5">
              <RouterLink
                :to="{ name: 'admin-azure-container-browser', params: { id: container.id } }"
                class="px-2.5 py-1.5 rounded-md bg-slate-900 hover:bg-slate-800 text-white dark:bg-slate-100 dark:hover:bg-white dark:text-slate-950 text-xs font-semibold transition-colors inline-flex items-center gap-1"
              >
                <Folder class="w-3 h-3" />
                <span>Browse</span>
              </RouterLink>

              <button
                type="button"
                class="px-2.5 py-1.5 rounded-md bg-teal-500/10 hover:bg-teal-500/20 text-teal-700 dark:text-teal-300 text-xs font-semibold transition-colors inline-flex items-center gap-1"
                @click="openIssueCredentialModal(container.id)"
              >
                <KeyRound class="w-3 h-3" />
                <span>Issue Key</span>
              </button>

              <button
                type="button"
                class="px-2.5 py-1.5 rounded-md bg-slate-100 hover:bg-slate-200 text-slate-700 dark:bg-slate-800 dark:hover:bg-slate-700 dark:text-slate-300 text-xs font-medium transition-colors"
                @click="openEditAccessModal(container)"
              >
                Access
              </button>
            </div>

            <div class="flex items-center gap-1">
              <button
                type="button"
                :disabled="store.refreshingContainerId === container.id"
                class="p-1.5 rounded-md hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-500 hover:text-teal-600 dark:text-slate-400 dark:hover:text-teal-300 transition-colors disabled:opacity-50"
                :aria-label="`Refresh stats for ${container.name}`"
                title="Refresh File Count & Space"
                @click="store.refreshContainerStats(container.id)"
              >
                <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin': store.refreshingContainerId === container.id }" />
              </button>
              <button
                type="button"
                class="p-1.5 rounded-md hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-500 hover:text-slate-800 dark:text-slate-400 dark:hover:text-slate-200 transition-colors"
                :aria-label="`Inspect details and blobs in ${container.name}`"
                title="Details &amp; Blobs"
                @click="openBlobsModal(container)"
              >
                <Eye class="w-3.5 h-3.5" />
              </button>
              <button
                type="button"
                class="p-1.5 rounded-md hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-500 hover:text-rose-500 dark:text-slate-400 transition-colors"
                :aria-label="`Delete container ${container.name}`"
                title="Delete Container"
                @click="confirmDeleteContainer(container)"
              >
                <Trash2 class="w-3.5 h-3.5" />
              </button>
            </div>
          </div>
        </article>
      </div>
    </section>

    <!-- Scoped Credentials Panel -->
    <section
      v-show="activeTab === 'credentials'"
      id="panel-credentials"
      role="tabpanel"
      aria-labelledby="tab-credentials"
      class="space-y-4"
    >
      <!-- Filter Toolbar -->
      <search class="bg-white border border-slate-200 dark:bg-slate-900 dark:border-slate-800 rounded-xl p-4 flex flex-col sm:flex-row sm:items-center gap-3 shadow-xs">
        <div class="flex-1 min-w-0">
          <label for="filter-container" class="block text-xs font-medium text-slate-600 dark:text-slate-400 mb-1">
            Filter by Container
          </label>
          <select
            id="filter-container"
            v-model="filterContainerId"
            class="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-950 px-3 py-2 text-sm text-slate-900 dark:text-slate-100"
          >
            <option value="">All Containers</option>
            <option v-for="c in store.containers" :key="c.id" :value="String(c.id)">
              {{ c.name }}
            </option>
          </select>
        </div>

        <div class="w-full sm:w-48">
          <label for="filter-status" class="block text-xs font-medium text-slate-600 dark:text-slate-400 mb-1">
            Filter by Status
          </label>
          <select
            id="filter-status"
            v-model="filterStatus"
            class="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-950 px-3 py-2 text-sm text-slate-900 dark:text-slate-100"
          >
            <option value="">All Statuses</option>
            <option value="active">Active</option>
            <option value="revoked">Revoked</option>
            <option value="expired">Expired</option>
          </select>
        </div>
      </search>

      <!-- Responsive Credentials Table -->
      <div
        tabindex="0"
        role="region"
        aria-labelledby="credentials-table-caption"
        class="bg-white border border-slate-200 dark:bg-slate-900 dark:border-slate-800 rounded-xl overflow-x-auto shadow-xs"
      >
        <table class="w-full text-left border-collapse text-sm">
          <caption id="credentials-table-caption" class="sr-only">
            Container-scoped Azure Storage SAS credentials
          </caption>
          <thead class="bg-slate-50 dark:bg-slate-950/60 border-b border-slate-200 dark:border-slate-800 text-xs uppercase tracking-wider text-slate-500 dark:text-slate-400">
            <tr>
              <th scope="col" class="px-4 py-3 font-semibold">Credential</th>
              <th scope="col" class="px-4 py-3 font-semibold">Container Scope</th>
              <th scope="col" class="px-4 py-3 font-semibold">Permissions</th>
              <th scope="col" class="px-4 py-3 font-semibold">Constraints &amp; Expiry</th>
              <th scope="col" class="px-4 py-3 font-semibold">Status</th>
              <th scope="col" class="px-4 py-3 font-semibold text-right">Actions</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
            <tr v-if="filteredCredentials.length === 0">
              <td colspan="6" class="px-4 py-10 text-center text-xs text-slate-500 dark:text-slate-400">
                No container-scoped credentials match your current filter.
              </td>
            </tr>

            <tr
              v-for="cred in filteredCredentials"
              :key="cred.id"
              class="hover:bg-slate-50/70 dark:hover:bg-slate-800/30 transition-colors"
            >
              <th scope="row" class="px-4 py-3.5 font-medium text-slate-900 dark:text-slate-100 align-top">
                <div class="flex items-center gap-2">
                  <span>{{ cred.name }}</span>
                  <span
                    v-if="cred.credential_type === 'policy_sas'"
                    class="px-1.5 py-0.5 rounded text-[10px] font-mono bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 border border-emerald-500/20"
                    :title="`Stored Access Policy: ${cred.policy_id}`"
                  >
                    POLICY
                  </span>
                </div>
                <p class="text-[11px] font-mono text-slate-400 mt-1 max-w-xs truncate" :title="cred.token_preview">
                  {{ cred.token_preview }}
                </p>
              </th>

              <td class="px-4 py-3.5 align-top">
                <span class="font-mono text-xs px-2 py-1 rounded bg-slate-100 dark:bg-slate-800 text-slate-800 dark:text-slate-200">
                  {{ cred.container?.name || '—' }}
                </span>
              </td>

              <td class="px-4 py-3.5 align-top">
                <div class="text-xs font-semibold text-slate-800 dark:text-slate-200">
                  {{ presetLabel(cred.permission_preset) }}
                </div>
                <div class="flex flex-wrap gap-1 mt-1">
                  <span
                    v-for="label in cred.permission_labels"
                    :key="label"
                    class="px-1.5 py-0.5 rounded text-[10px] font-medium bg-teal-500/10 text-teal-700 dark:text-teal-300 border border-teal-500/20"
                  >
                    {{ label }}
                  </span>
                  <span class="px-1.5 py-0.5 rounded text-[10px] font-mono bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300">
                    sp={{ cred.permissions }}
                  </span>
                </div>
              </td>

              <td class="px-4 py-3.5 align-top text-xs text-slate-600 dark:text-slate-400 space-y-1">
                <div>
                  Expires:
                  <span class="font-medium text-slate-800 dark:text-slate-200">
                    {{ cred.expires_at ? formatDate(cred.expires_at) : 'Never (Until Revoked)' }}
                  </span>
                </div>
                <div class="flex flex-wrap gap-2 text-[11px]">
                  <span class="font-mono">{{ cred.protocol }}</span>
                  <span v-if="cred.allowed_ip" class="font-mono text-sky-600 dark:text-sky-400">IP: {{ cred.allowed_ip }}</span>
                </div>
              </td>

              <td class="px-4 py-3.5 align-top">
                <span
                  :class="[
                    'inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-xs font-medium border capitalize',
                    cred.status === 'active'
                      ? 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 border-emerald-500/20'
                      : cred.status === 'revoked'
                      ? 'bg-rose-500/10 text-rose-700 dark:text-rose-300 border-rose-500/20'
                      : 'bg-amber-500/10 text-amber-700 dark:text-amber-300 border-amber-500/20',
                  ]"
                >
                  {{ cred.status }}
                </span>
              </td>

              <td class="px-4 py-3.5 align-top text-right">
                <div class="inline-flex items-center justify-end gap-1">
                  <button
                    type="button"
                    class="px-2 py-1 rounded text-xs font-medium bg-slate-100 hover:bg-slate-200 text-slate-700 dark:bg-slate-800 dark:hover:bg-slate-700 dark:text-slate-200 transition-colors"
                    @click="handleRevealSecret(cred)"
                  >
                    Secrets
                  </button>
                  <button
                    type="button"
                    class="px-2 py-1 rounded text-xs font-medium bg-slate-100 hover:bg-slate-200 text-teal-700 dark:bg-slate-800 dark:hover:bg-slate-700 dark:text-teal-300 transition-colors"
                    @click="store.verifyCredential(cred.id)"
                  >
                    Verify
                  </button>
                  <button
                    v-if="cred.status === 'active'"
                    type="button"
                    class="px-2 py-1 rounded text-xs font-medium bg-rose-500/10 hover:bg-rose-500/20 text-rose-600 dark:text-rose-400 transition-colors"
                    @click="handleRevokeCredential(cred)"
                  >
                    Revoke
                  </button>
                  <button
                    type="button"
                    class="p-1.5 rounded text-slate-400 hover:text-rose-500 hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors"
                    :aria-label="`Delete credential ${cred.name}`"
                    title="Delete record"
                    @click="handleDeleteCredential(cred)"
                  >
                    <Trash2 class="w-3.5 h-3.5" />
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <!-- Create Container Modal -->
    <Modal v-model="showCreateContainer" title="Create Azure Storage Container">
      <form id="create-container-form" class="space-y-5" @submit.prevent="submitCreateContainer">
        <div
          v-if="containerFormError"
          role="alert"
          class="p-3 rounded-lg bg-rose-500/10 border border-rose-500/20 text-rose-700 dark:text-rose-300 text-xs"
        >
          {{ containerFormError }}
        </div>

        <div>
          <label for="container-name-input" class="block text-sm font-medium text-slate-800 dark:text-slate-200 mb-1">
            Container Name <span aria-hidden="true" class="text-rose-500">*</span>
          </label>
          <input
            id="container-name-input"
            v-model="containerForm.name"
            type="text"
            name="name"
            required
            minlength="3"
            maxlength="63"
            autocomplete="off"
            autocorrect="off"
            autocapitalize="none"
            spellcheck="false"
            aria-describedby="container-name-help"
            :aria-invalid="Boolean(containerNameValidationError)"
            placeholder="e.g. client-assets-prod"
            class="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-950 px-3 py-2.5 text-sm font-mono text-slate-900 dark:text-slate-100"
            @blur="validateContainerNameField"
            @input="containerNameValidationError = ''"
          />
          <p id="container-name-help" class="text-xs text-slate-500 dark:text-slate-400 mt-1">
            3–63 characters: lowercase letters, numbers, and single hyphens only.
          </p>
          <p v-if="containerNameValidationError" class="text-xs text-rose-600 dark:text-rose-400 mt-1">
            {{ containerNameValidationError }}
          </p>
        </div>

        <fieldset class="space-y-2.5">
          <legend class="text-sm font-medium text-slate-800 dark:text-slate-200 mb-1">
            Public Access Level
          </legend>

          <label
            v-for="option in accessOptions"
            :key="option.value"
            :for="`create-access-${option.value}`"
            :class="[
              'flex items-start gap-3 p-3 rounded-lg border cursor-pointer transition-colors',
              containerForm.access_level === option.value
                ? 'border-teal-500 bg-teal-500/5'
                : 'border-slate-200 dark:border-slate-800 hover:border-slate-300 dark:hover:border-slate-700',
            ]"
          >
            <input
              :id="`create-access-${option.value}`"
              v-model="containerForm.access_level"
              type="radio"
              name="access_level"
              :value="option.value"
              class="mt-1 accent-teal-500"
            />
            <div>
              <span class="block text-sm font-semibold text-slate-900 dark:text-slate-100">{{ option.title }}</span>
              <span class="block text-xs text-slate-500 dark:text-slate-400">{{ option.description }}</span>
            </div>
          </label>
        </fieldset>
      </form>

      <template #footer>
        <button
          type="button"
          class="px-4 py-2 rounded-lg border border-slate-300 dark:border-slate-700 text-xs font-semibold text-slate-700 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800"
          @click="showCreateContainer = false"
        >
          Cancel
        </button>
        <button
          type="submit"
          form="create-container-form"
          :disabled="submittingContainer"
          class="px-4 py-2 rounded-lg bg-teal-500 hover:bg-teal-600 text-white dark:text-slate-950 text-xs font-semibold disabled:opacity-50"
        >
          {{ submittingContainer ? 'Creating...' : 'Create Container' }}
        </button>
      </template>
    </Modal>

    <!-- Edit Container Access Modal -->
    <Modal v-model="showEditAccess" :title="`Access Policy: ${editingContainer?.name || ''}`">
      <form id="edit-access-form" class="space-y-4" @submit.prevent="submitUpdateAccess">
        <div
          v-if="editAccessError"
          role="alert"
          class="p-3 rounded-lg bg-rose-500/10 border border-rose-500/20 text-rose-700 dark:text-rose-300 text-xs"
        >
          {{ editAccessError }}
        </div>

        <fieldset class="space-y-2.5">
          <legend class="text-sm font-medium text-slate-800 dark:text-slate-200 mb-1">
            Select Anonymous Public Access Level
          </legend>

          <label
            v-for="option in accessOptions"
            :key="option.value"
            :for="`edit-access-${option.value}`"
            :class="[
              'flex items-start gap-3 p-3 rounded-lg border cursor-pointer transition-colors',
              editAccessLevel === option.value
                ? 'border-teal-500 bg-teal-500/5'
                : 'border-slate-200 dark:border-slate-800 hover:border-slate-300 dark:hover:border-slate-700',
            ]"
          >
            <input
              :id="`edit-access-${option.value}`"
              v-model="editAccessLevel"
              type="radio"
              name="edit_access_level"
              :value="option.value"
              class="mt-1 accent-teal-500"
            />
            <div>
              <span class="block text-sm font-semibold text-slate-900 dark:text-slate-100">{{ option.title }}</span>
              <span class="block text-xs text-slate-500 dark:text-slate-400">{{ option.description }}</span>
            </div>
          </label>
        </fieldset>
      </form>

      <template #footer>
        <button
          type="button"
          class="px-4 py-2 rounded-lg border border-slate-300 dark:border-slate-700 text-xs font-semibold text-slate-700 dark:text-slate-300"
          @click="showEditAccess = false"
        >
          Cancel
        </button>
        <button
          type="submit"
          form="edit-access-form"
          :disabled="submittingAccess"
          class="px-4 py-2 rounded-lg bg-teal-500 hover:bg-teal-600 text-white dark:text-slate-950 text-xs font-semibold disabled:opacity-50"
        >
          {{ submittingAccess ? 'Updating...' : 'Save Access Level' }}
        </button>
      </template>
    </Modal>

    <!-- Issue Container-Scoped Credential Modal -->
    <Modal v-model="showIssueCredential" title="Issue Container-Scoped Credential (SAS)">
      <form id="issue-credential-form" class="space-y-5" @submit.prevent="submitIssueCredential">
        <div
          v-if="credentialFormError"
          role="alert"
          class="p-3 rounded-lg bg-rose-500/10 border border-rose-500/20 text-rose-700 dark:text-rose-300 text-xs"
        >
          {{ credentialFormError }}
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label for="cred-container" class="block text-sm font-medium text-slate-800 dark:text-slate-200 mb-1">
              Target Container <span aria-hidden="true" class="text-rose-500">*</span>
            </label>
            <select
              id="cred-container"
              v-model="credentialForm.azure_storage_container_id"
              name="azure_storage_container_id"
              required
              class="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-950 px-3 py-2.5 text-sm font-mono text-slate-900 dark:text-slate-100"
            >
              <option value="" disabled>Select container...</option>
              <option v-for="c in store.containers" :key="c.id" :value="c.id">
                {{ c.name }} ({{ c.access_level }})
              </option>
            </select>
          </div>

          <div>
            <label for="cred-name" class="block text-sm font-medium text-slate-800 dark:text-slate-200 mb-1">
              Credential Label <span aria-hidden="true" class="text-rose-500">*</span>
            </label>
            <input
              id="cred-name"
              v-model="credentialForm.name"
              type="text"
              name="name"
              required
              placeholder="e.g. Media Read-Only Client"
              class="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-950 px-3 py-2.5 text-sm text-slate-900 dark:text-slate-100"
            />
          </div>
        </div>

        <fieldset class="space-y-2">
          <legend class="text-sm font-medium text-slate-800 dark:text-slate-200 mb-1">
            Permission Preset
          </legend>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
            <label
              v-for="preset in permissionPresets"
              :key="preset.value"
              :for="`preset-${preset.value}`"
              :class="[
                'flex items-start gap-2.5 p-2.5 rounded-lg border cursor-pointer transition-colors',
                credentialForm.permission_preset === preset.value
                  ? 'border-teal-500 bg-teal-500/5'
                  : 'border-slate-200 dark:border-slate-800 hover:border-slate-300 dark:hover:border-slate-700',
              ]"
            >
              <input
                :id="`preset-${preset.value}`"
                v-model="credentialForm.permission_preset"
                type="radio"
                name="permission_preset"
                :value="preset.value"
                class="mt-0.5 accent-teal-500"
              />
              <div>
                <span class="block text-xs font-semibold text-slate-900 dark:text-slate-100">{{ preset.label }}</span>
                <span class="block text-[11px] text-slate-500 dark:text-slate-400">{{ preset.summary }}</span>
              </div>
            </label>
          </div>
        </fieldset>

        <fieldset class="space-y-2">
          <legend class="text-sm font-medium text-slate-800 dark:text-slate-200 mb-1">
            Granular Container Permissions
          </legend>
          <div class="grid grid-cols-2 sm:grid-cols-3 gap-2">
            <label
              v-for="perm in permissionFlags"
              :key="perm.flag"
              :for="`perm-flag-${perm.flag}`"
              class="flex items-center gap-2 p-2 rounded-lg border border-slate-200 dark:border-slate-800 text-xs cursor-pointer"
            >
              <input
                :id="`perm-flag-${perm.flag}`"
                v-model="selectedFlags"
                type="checkbox"
                :value="perm.flag"
                class="accent-teal-500"
                @change="onManualPermissionToggle"
              />
              <span class="font-medium text-slate-800 dark:text-slate-200">{{ perm.label }}</span>
              <span class="ml-auto font-mono text-[10px] text-slate-400">({{ perm.flag }})</span>
            </label>
          </div>
        </fieldset>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label for="cred-ttl" class="block text-sm font-medium text-slate-800 dark:text-slate-200 mb-1">
              Validity Duration
            </label>
            <select
              id="cred-ttl"
              v-model="credentialForm.ttl_hours"
              name="ttl_hours"
              class="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-950 px-3 py-2.5 text-sm text-slate-900 dark:text-slate-100"
            >
              <option :value="1">1 Hour</option>
              <option :value="24">24 Hours (1 Day)</option>
              <option :value="168">7 Days</option>
              <option :value="720">30 Days</option>
              <option :value="2160">90 Days</option>
              <option value="never">Never Expire (Until Revoked)</option>
              <option value="custom">Custom Expiry Date</option>
            </select>
          </div>

          <div>
            <label for="cred-allowed-ip" class="block text-sm font-medium text-slate-800 dark:text-slate-200 mb-1">
              Allowed IP / Range (Optional)
            </label>
            <input
              id="cred-allowed-ip"
              v-model="credentialForm.allowed_ip"
              type="text"
              name="allowed_ip"
              autocomplete="off"
              placeholder="e.g. 203.0.113.10"
              class="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-950 px-3 py-2.5 text-sm font-mono text-slate-900 dark:text-slate-100"
            />
          </div>
        </div>

        <div v-if="credentialForm.ttl_hours === 'custom'">
          <label for="cred-expires-at" class="block text-sm font-medium text-slate-800 dark:text-slate-200 mb-1">
            Custom Expiration (UTC/Local)
          </label>
          <input
            id="cred-expires-at"
            v-model="credentialForm.expires_at"
            type="datetime-local"
            name="expires_at"
            required
            class="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-950 px-3 py-2 text-sm text-slate-900 dark:text-slate-100"
          />
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 items-start">
          <fieldset class="space-y-1.5">
            <legend class="text-xs font-medium text-slate-700 dark:text-slate-300">Allowed Protocol</legend>
            <div class="flex items-center gap-4 pt-1 text-xs">
              <label for="proto-https" class="inline-flex items-center gap-1.5 cursor-pointer">
                <input id="proto-https" v-model="credentialForm.protocol" type="radio" value="https" class="accent-teal-500" />
                <span>HTTPS Only</span>
              </label>
              <label for="proto-both" class="inline-flex items-center gap-1.5 cursor-pointer">
                <input id="proto-both" v-model="credentialForm.protocol" type="radio" value="https,http" class="accent-teal-500" />
                <span>HTTPS &amp; HTTP</span>
              </label>
            </div>
          </fieldset>

          <div class="pt-1">
            <label for="cred-stored-policy" class="flex items-start gap-2.5 cursor-pointer text-xs">
              <input
                id="cred-stored-policy"
                v-model="credentialForm.use_stored_policy"
                type="checkbox"
                :disabled="credentialForm.ttl_hours === 'never'"
                class="mt-0.5 accent-teal-500 disabled:opacity-60"
              />
              <span>
                <strong class="block text-slate-900 dark:text-slate-100">Back with Stored Access Policy</strong>
                <span class="text-slate-500 dark:text-slate-400">
                  <template v-if="credentialForm.ttl_hours === 'never'">
                    Required for non-expiring credentials: attaches an Azure Container ACL policy (<code class="font-mono">si</code>) with no expiry so access remains valid until revoked (max 5 per container).
                  </template>
                  <template v-else>
                    Attaches an Azure Container ACL policy (<code class="font-mono">si</code>) so the token can be revoked server-side on Azure (max 5 per container).
                  </template>
                </span>
              </span>
            </label>
          </div>
        </div>
      </form>

      <template #footer>
        <button
          type="button"
          class="px-4 py-2 rounded-lg border border-slate-300 dark:border-slate-700 text-xs font-semibold text-slate-700 dark:text-slate-300"
          @click="showIssueCredential = false"
        >
          Cancel
        </button>
        <button
          type="submit"
          form="issue-credential-form"
          :disabled="submittingCredential"
          class="px-4 py-2 rounded-lg bg-teal-500 hover:bg-teal-600 text-white dark:text-slate-950 text-xs font-semibold disabled:opacity-50"
        >
          {{ submittingCredential ? 'Generating...' : 'Generate Scoped Credential' }}
        </button>
      </template>
    </Modal>

    <!-- Reveal / Copy Secrets Modal -->
    <Modal v-model="showSecretsModal" :title="`Container-Scoped Credential: ${activeSecretsTitle}`">
      <div v-if="activeSecrets" class="space-y-4">
        <div class="p-3 rounded-lg bg-teal-500/10 border border-teal-500/20 text-xs text-teal-800 dark:text-teal-200">
          This credential is scoped strictly to its target container (<code class="font-mono">sr=c</code>) with its assigned permission flags.
        </div>

        <div v-for="field in secretFields" :key="field.key" class="space-y-1.5">
          <div class="flex items-center justify-between gap-2">
            <span class="text-xs font-semibold text-slate-800 dark:text-slate-200">{{ field.label }}</span>
            <div class="flex items-center gap-2">
              <span
                role="status"
                class="text-[11px] font-medium text-emerald-600 dark:text-emerald-400 transition-opacity"
                :class="copiedField === field.key ? 'opacity-100' : 'opacity-0'"
              >
                {{ copiedField === field.key ? copyStatusText : '' }}
              </span>
              <button
                type="button"
                :aria-label="`Copy ${field.label}`"
                class="min-w-6 min-h-6 px-2.5 py-1 rounded-md bg-slate-100 hover:bg-slate-200 text-slate-700 dark:bg-slate-800 dark:hover:bg-slate-700 dark:text-slate-200 text-xs font-medium inline-flex items-center gap-1.5 transition-colors"
                @click="copySecretValue(field.key, activeSecrets[field.key])"
              >
                <Check v-if="copiedField === field.key" class="w-3.5 h-3.5 text-emerald-500" aria-hidden="true" />
                <Copy v-else class="w-3.5 h-3.5" aria-hidden="true" />
                <span>{{ copiedField === field.key ? 'Copied' : 'Copy' }}</span>
              </button>
            </div>
          </div>
          <pre class="p-3 rounded-lg bg-slate-950 text-slate-100 text-xs font-mono overflow-x-auto select-all border border-slate-800"><code>{{ activeSecrets[field.key] }}</code></pre>
        </div>
      </div>

      <template #footer>
        <button
          type="button"
          class="px-4 py-2 rounded-lg bg-slate-900 dark:bg-slate-100 text-white dark:text-slate-950 text-xs font-semibold"
          @click="showSecretsModal = false"
        >
          Done
        </button>
      </template>
    </Modal>

    <!-- Container Details & Blobs Modal -->
    <Modal v-model="showBlobsModal" :title="`Container Details: ${inspectingContainer?.name || ''}`">
      <div class="space-y-4">
        <div v-if="inspectingContainer" class="space-y-3">
          <div class="grid grid-cols-2 sm:grid-cols-3 gap-3 p-3 rounded-lg bg-slate-50 dark:bg-slate-950/60 border border-slate-200 dark:border-slate-800 text-xs">
            <div>
              <span class="text-slate-500 dark:text-slate-400 block">Files Count</span>
              <span class="font-mono font-bold text-slate-900 dark:text-slate-100">{{ inspectingContainer.blob_count ?? 0 }}</span>
            </div>
            <div>
              <span class="text-slate-500 dark:text-slate-400 block">Space Used</span>
              <span class="font-mono font-bold text-slate-900 dark:text-slate-100">{{ formatBytes(inspectingContainer.total_size_bytes) }}</span>
            </div>
            <div>
              <span class="text-slate-500 dark:text-slate-400 block">Access Level</span>
              <span class="font-semibold text-slate-900 dark:text-slate-100">{{ accessLabel(inspectingContainer.access_level) }}</span>
            </div>
            <div>
              <span class="text-slate-500 dark:text-slate-400 block">Lease Status / State</span>
              <span class="font-mono text-slate-800 dark:text-slate-200">
                {{ inspectingContainer.lease_status || 'unlocked' }} / {{ inspectingContainer.lease_state || 'available' }}
              </span>
            </div>
            <div>
              <span class="text-slate-500 dark:text-slate-400 block">Immutability / Legal Hold</span>
              <span class="text-slate-800 dark:text-slate-200">
                {{ inspectingContainer.has_immutability_policy ? 'Immutable' : 'Standard' }}
                {{ inspectingContainer.has_legal_hold ? '• Legal Hold' : '' }}
              </span>
            </div>
            <div>
              <span class="text-slate-500 dark:text-slate-400 block">Last Blob Activity</span>
              <span class="text-slate-800 dark:text-slate-200">{{ formatDate(inspectingContainer.last_blob_modified_at) }}</span>
            </div>
            <div class="col-span-2 sm:col-span-3">
              <span class="text-slate-500 dark:text-slate-400 block">Container URL</span>
              <span class="font-mono text-[11px] text-slate-700 dark:text-slate-300 break-all">{{ inspectingContainer.container_url }}</span>
            </div>
            <div v-if="inspectingContainer.default_encryption_scope || inspectingContainer.etag" class="col-span-2 sm:col-span-3 flex flex-wrap gap-4 text-[11px] text-slate-500">
              <span v-if="inspectingContainer.default_encryption_scope">Encryption: <code class="font-mono">{{ inspectingContainer.default_encryption_scope }}</code></span>
              <span v-if="inspectingContainer.etag">ETag: <code class="font-mono">{{ inspectingContainer.etag }}</code></span>
            </div>
          </div>

          <div
            v-if="inspectingContainer.metadata?.access_tiers && Object.keys(inspectingContainer.metadata.access_tiers).length > 0"
            class="flex flex-wrap items-center gap-2 text-[11px]"
          >
            <span class="text-slate-500 dark:text-slate-400 font-medium">Access Tiers:</span>
            <span
              v-for="(tierInfo, tierName) in inspectingContainer.metadata.access_tiers"
              :key="tierName"
              class="px-2 py-0.5 rounded bg-sky-500/10 text-sky-700 dark:text-sky-300 border border-sky-500/20 font-mono"
            >
              {{ tierName }}: {{ tierInfo.count }} ({{ formatBytes(tierInfo.bytes) }})
            </span>
          </div>
        </div>

        <div class="flex items-center justify-between">
          <h4 class="text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
            Blobs Preview (up to 50)
          </h4>
          <button
            v-if="inspectingContainer"
            type="button"
            :disabled="store.refreshingContainerId === inspectingContainer.id"
            class="px-2.5 py-1 rounded-md bg-slate-100 hover:bg-slate-200 dark:bg-slate-800 dark:hover:bg-slate-700 text-xs font-medium text-slate-700 dark:text-slate-200 inline-flex items-center gap-1.5 disabled:opacity-50"
            @click="refreshInspectedContainer"
          >
            <RefreshCw class="w-3 h-3" :class="{ 'animate-spin': store.refreshingContainerId === inspectingContainer.id }" />
            <span>Refresh Metrics</span>
          </button>
        </div>

        <div v-if="loadingBlobs" class="py-6 text-center text-xs text-slate-500">
          Loading blobs...
        </div>
        <div v-else-if="blobsError" class="p-3 rounded-lg bg-rose-500/10 border border-rose-500/20 text-xs text-rose-600 dark:text-rose-400">
          {{ blobsError }}
        </div>
        <div v-else-if="containerBlobs.length === 0" class="py-6 text-center text-xs text-slate-500 dark:text-slate-400">
          No blobs found in this container.
        </div>
        <div v-else class="overflow-x-auto">
          <table class="w-full text-left text-xs border-collapse">
            <thead class="border-b border-slate-200 dark:border-slate-800 text-slate-500">
              <tr>
                <th scope="col" class="py-2 pr-4 font-semibold">Blob Name</th>
                <th scope="col" class="py-2 pr-4 font-semibold">Size</th>
                <th scope="col" class="py-2 pr-4 font-semibold">Tier</th>
                <th scope="col" class="py-2 font-semibold">Content Type</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
              <tr v-for="blob in containerBlobs" :key="blob.name">
                <td class="py-2 pr-4 font-mono text-slate-900 dark:text-slate-100">{{ blob.name }}</td>
                <td class="py-2 pr-4 text-slate-600 dark:text-slate-400">{{ formatBytes(blob.size) }}</td>
                <td class="py-2 pr-4 font-mono text-slate-500">{{ blob.access_tier || '—' }}</td>
                <td class="py-2 font-mono text-slate-500">{{ blob.content_type || '—' }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </Modal>

    <!-- Delete Container Confirmation Modal -->
    <Modal v-model="showDeleteContainerModal" title="Delete Azure Container">
      <div class="space-y-3 text-sm">
        <p class="text-slate-700 dark:text-slate-300">
          Are you sure you want to delete container <code class="font-mono font-bold">{{ deletingContainer?.name }}</code>?
        </p>
        <p class="text-xs text-rose-600 dark:text-rose-400">
          This will delete the container on Azure Storage (in Live Mode) and revoke/remove all local scoped credentials attached to it.
        </p>
      </div>

      <template #footer>
        <button
          type="button"
          class="px-4 py-2 rounded-lg border border-slate-300 dark:border-slate-700 text-xs font-semibold text-slate-700 dark:text-slate-300"
          @click="showDeleteContainerModal = false"
        >
          Cancel
        </button>
        <button
          type="button"
          :disabled="deleting"
          class="px-4 py-2 rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-xs font-semibold disabled:opacity-50"
          @click="executeDeleteContainer"
        >
          {{ deleting ? 'Deleting...' : 'Delete Container' }}
        </button>
      </template>
    </Modal>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useAzureStorageAdminStore } from '@/stores/azureStorageAdmin'
import Modal from '@/components/Modal.vue'
import {
  Activity,
  AlertCircle,
  Check,
  CheckCircle2,
  Cloud,
  Copy,
  Database,
  Eye,
  FlaskConical,
  Folder,
  FolderPlus,
  Globe,
  Info,
  KeyRound,
  Lock,
  Plus,
  RefreshCw,
  ShieldCheck,
  ShieldOff,
  Trash2,
  X,
} from 'lucide-vue-next'

const store = useAzureStorageAdminStore()

const activeTab = ref('containers')
const filterContainerId = ref('')
const filterStatus = ref('')

const accessOptions = [
  {
    value: 'private',
    title: 'Private (No anonymous access)',
    description: 'Only authenticated SharedKey or container-scoped SAS tokens can access blobs.',
  },
  {
    value: 'blob',
    title: 'Blob (Public read for blobs only)',
    description: 'Anonymous clients can read blobs by URL, but cannot list container contents.',
  },
  {
    value: 'container',
    title: 'Container (Public read & list)',
    description: 'Anonymous clients can both list blobs in the container and read any blob.',
  },
]

const permissionPresets = [
  { value: 'read_only', label: 'Read Only', summary: 'Read & List (rl)', flags: ['r', 'l'] },
  { value: 'write_only', label: 'Write Only', summary: 'Add, Create & Write (acw)', flags: ['a', 'c', 'w'] },
  { value: 'read_write', label: 'Read & Write', summary: 'Read, Add, Create, Write, List (racwl)', flags: ['r', 'a', 'c', 'w', 'l'] },
  { value: 'full_access', label: 'Full Container Access', summary: 'All including Delete (racwdl)', flags: ['r', 'a', 'c', 'w', 'd', 'l'] },
  { value: 'custom', label: 'Custom Permissions', summary: 'Choose exact Azure SAS flags', flags: null },
]

const permissionFlags = [
  { flag: 'r', label: 'Read' },
  { flag: 'a', label: 'Add' },
  { flag: 'c', label: 'Create' },
  { flag: 'w', label: 'Write' },
  { flag: 'd', label: 'Delete' },
  { flag: 'l', label: 'List' },
]

const secretFields = [
  { key: 'sas_url', label: 'Container SAS URL' },
  { key: 'sas_token', label: 'SAS Query Token' },
  { key: 'connection_string', label: 'SAS Connection String' },
]

// Create Container Modal State
const showCreateContainer = ref(false)
const submittingContainer = ref(false)
const containerFormError = ref('')
const containerNameValidationError = ref('')
const containerForm = reactive({
  name: '',
  access_level: 'private',
})

// Edit Access Modal State
const showEditAccess = ref(false)
const editingContainer = ref(null)
const editAccessLevel = ref('private')
const editAccessError = ref('')
const submittingAccess = ref(false)

// Issue Credential Modal State
const showIssueCredential = ref(false)
const submittingCredential = ref(false)
const credentialFormError = ref('')
const selectedFlags = ref(['r', 'l'])
const credentialForm = reactive({
  azure_storage_container_id: '',
  name: '',
  permission_preset: 'read_only',
  ttl_hours: 24,
  expires_at: '',
  protocol: 'https',
  allowed_ip: '',
  use_stored_policy: false,
})

// Secrets Modal State
const showSecretsModal = ref(false)
const activeSecrets = ref(null)
const activeSecretsTitle = ref('')
const copiedField = ref('')
const copyStatusText = ref('')
let copyTimer = null
let lastCopyMessage = ''

// Blobs Inspector Modal State
const showBlobsModal = ref(false)
const inspectingContainer = ref(null)
const loadingBlobs = ref(false)
const blobsError = ref('')
const containerBlobs = ref([])

// Delete Container Modal State
const showDeleteContainerModal = ref(false)
const deletingContainer = ref(null)
const deleting = ref(false)

const showDefaultContainerQuickImport = computed(() => {
  const def = store.account.default_container
  if (!def) {
    return false
  }
  return !store.containers.some((c) => c.name === def)
})

const filteredCredentials = computed(() => {
  return store.credentials.filter((cred) => {
    if (filterContainerId.value && String(cred.azure_storage_container_id) !== filterContainerId.value) {
      return false
    }
    if (filterStatus.value && cred.status !== filterStatus.value) {
      return false
    }
    return true
  })
})

watch(
  () => credentialForm.permission_preset,
  (newPreset) => {
    const found = permissionPresets.find((p) => p.value === newPreset)
    if (found && found.flags) {
      selectedFlags.value = [...found.flags]
    }
  }
)

watch(
  () => credentialForm.ttl_hours,
  (newTtl) => {
    if (newTtl === 'never') {
      credentialForm.use_stored_policy = true
    }
  }
)

const onManualPermissionToggle = () => {
  credentialForm.permission_preset = 'custom'
}

const toggleMode = async () => {
  await store.setSimulateMode(!store.account.simulate)
}

const openCreateContainerModal = (prefillName = '') => {
  containerForm.name = prefillName
  containerForm.access_level = 'private'
  containerFormError.value = ''
  containerNameValidationError.value = ''
  showCreateContainer.value = true
}

const validateContainerNameField = () => {
  const name = containerForm.name.trim()
  if (!name) {
    return true
  }
  if (!/^[a-z0-9](?!.*--)[a-z0-9-]{1,61}[a-z0-9]$/.test(name)) {
    containerNameValidationError.value =
      'Invalid Azure container name. Use 3–63 lowercase letters, numbers, or single hyphens.'
    return false
  }
  containerNameValidationError.value = ''
  return true
}

const submitCreateContainer = async () => {
  if (!validateContainerNameField()) {
    return
  }

  submittingContainer.value = true
  containerFormError.value = ''
  try {
    await store.createContainer({
      name: containerForm.name.trim(),
      access_level: containerForm.access_level,
    })
    showCreateContainer.value = false
  } catch (err) {
    containerFormError.value = err.response?.data?.message || 'Failed to create container.'
  } finally {
    submittingContainer.value = false
  }
}

const openEditAccessModal = (container) => {
  editingContainer.value = container
  editAccessLevel.value = container.access_level
  editAccessError.value = ''
  showEditAccess.value = true
}

const submitUpdateAccess = async () => {
  if (!editingContainer.value) {
    return
  }

  submittingAccess.value = true
  editAccessError.value = ''
  try {
    await store.updateContainerAccess(editingContainer.value.id, editAccessLevel.value)
    showEditAccess.value = false
  } catch (err) {
    editAccessError.value = err.response?.data?.message || 'Failed to update container access level.'
  } finally {
    submittingAccess.value = false
  }
}

const openIssueCredentialModal = (containerId = null) => {
  credentialForm.azure_storage_container_id = containerId || store.containers[0]?.id || ''
  credentialForm.name = ''
  credentialForm.permission_preset = 'read_only'
  selectedFlags.value = ['r', 'l']
  credentialForm.ttl_hours = 24
  credentialForm.expires_at = ''
  credentialForm.protocol = 'https'
  credentialForm.allowed_ip = ''
  credentialForm.use_stored_policy = false
  credentialFormError.value = ''
  showIssueCredential.value = true
}

const submitIssueCredential = async () => {
  if (selectedFlags.value.length === 0) {
    credentialFormError.value = 'Please select at least one permission flag.'
    return
  }

  submittingCredential.value = true
  credentialFormError.value = ''

  const payload = {
    azure_storage_container_id: credentialForm.azure_storage_container_id,
    name: credentialForm.name,
    permission_preset: credentialForm.permission_preset,
    permissions: selectedFlags.value.join(''),
    protocol: credentialForm.protocol,
    allowed_ip: credentialForm.allowed_ip || null,
    use_stored_policy: credentialForm.use_stored_policy,
  }

  if (credentialForm.ttl_hours === 'never') {
    payload.never_expires = true
    payload.use_stored_policy = true
  } else if (credentialForm.ttl_hours === 'custom') {
    payload.expires_at = new Date(credentialForm.expires_at).toISOString()
  } else {
    payload.ttl_hours = Number(credentialForm.ttl_hours)
  }

  try {
    const response = await store.issueCredential(payload)
    showIssueCredential.value = false
    activeTab.value = 'credentials'
    activeSecretsTitle.value = response.credential.name
    activeSecrets.value = response.secrets
    copiedField.value = ''
    showSecretsModal.value = true
  } catch (err) {
    credentialFormError.value = err.response?.data?.message || 'Failed to issue container-scoped credential.'
  } finally {
    submittingCredential.value = false
  }
}

const handleRevealSecret = async (cred) => {
  try {
    const secrets = await store.revealCredentialSecret(cred.id)
    activeSecretsTitle.value = cred.name
    activeSecrets.value = secrets
    copiedField.value = ''
    showSecretsModal.value = true
  } catch (err) {
    store.setBanner('error', err.response?.data?.message || 'Failed to reveal credential secrets.')
  }
}

const copySecretValue = async (fieldKey, value) => {
  if (!value) {
    return
  }

  clearTimeout(copyTimer)
  let ok = false
  try {
    await navigator.clipboard.writeText(value)
    ok = true
  } catch {
    ok = false
  }

  let msg = ok ? 'Copied' : 'Copy failed'
  if (msg === lastCopyMessage) {
    msg += '\u00A0'
  }
  lastCopyMessage = msg

  copiedField.value = fieldKey
  copyStatusText.value = msg

  copyTimer = setTimeout(() => {
    copiedField.value = ''
    copyStatusText.value = ''
  }, 2000)
}

const handleRevokeCredential = async (cred) => {
  try {
    await store.revokeCredential(cred.id)
  } catch (err) {
    store.setBanner('error', err.response?.data?.message || 'Failed to revoke credential.')
  }
}

const handleDeleteCredential = async (cred) => {
  try {
    await store.deleteCredential(cred.id)
  } catch (err) {
    store.setBanner('error', err.response?.data?.message || 'Failed to delete credential.')
  }
}

const openBlobsModal = async (container) => {
  inspectingContainer.value = container
  containerBlobs.value = []
  blobsError.value = ''
  loadingBlobs.value = true
  showBlobsModal.value = true

  try {
    containerBlobs.value = await store.fetchContainerBlobs(container.id)
  } catch (err) {
    blobsError.value = err.response?.data?.message || 'Failed to list blobs in container.'
  } finally {
    loadingBlobs.value = false
  }
}

const refreshInspectedContainer = async () => {
  if (!inspectingContainer.value) {
    return
  }

  const updated = await store.refreshContainerStats(inspectingContainer.value.id)
  if (updated) {
    inspectingContainer.value = updated
  }
}

const confirmDeleteContainer = (container) => {
  deletingContainer.value = container
  showDeleteContainerModal.value = true
}

const executeDeleteContainer = async () => {
  if (!deletingContainer.value) {
    return
  }

  deleting.value = true
  try {
    await store.deleteContainer(deletingContainer.value.id)
    showDeleteContainerModal.value = false
  } catch (err) {
    store.setBanner('error', err.response?.data?.message || 'Failed to delete container.')
    showDeleteContainerModal.value = false
  } finally {
    deleting.value = false
  }
}

const accessLabel = (level) => {
  switch (level) {
    case 'blob':
      return 'Public (Blob)'
    case 'container':
      return 'Public (Container)'
    default:
      return 'Private'
  }
}

const accessBadgeClass = (level) => {
  switch (level) {
    case 'container':
      return 'bg-sky-500/10 text-sky-700 dark:text-sky-300 border-sky-500/20'
    case 'blob':
      return 'bg-indigo-500/10 text-indigo-700 dark:text-indigo-300 border-indigo-500/20'
    default:
      return 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300 border-slate-200 dark:border-slate-700'
  }
}

const presetLabel = (preset) => {
  return permissionPresets.find((p) => p.value === preset)?.label || preset
}

const formatDate = (value) => {
  if (!value) {
    return '—'
  }
  return new Date(value).toLocaleString()
}

const formatBytes = (bytes) => {
  if (!bytes) {
    return '0 B'
  }
  const units = ['B', 'KB', 'MB', 'GB', 'TB']
  const idx = Math.floor(Math.log(bytes) / Math.log(1024))
  return `${(bytes / Math.pow(1024, idx)).toFixed(1)} ${units[idx]}`
}

onMounted(() => {
  store.fetchOverview()
})
</script>
