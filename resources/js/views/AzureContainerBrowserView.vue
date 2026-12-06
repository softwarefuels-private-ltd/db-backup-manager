<template>
  <div class="space-y-6">
    <!-- Top Back Link & Page Header -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
      <div class="space-y-2">
        <RouterLink
          to="/admin/azure-storage"
          class="inline-flex items-center gap-1.5 text-xs font-semibold text-teal-600 dark:text-teal-400 hover:underline"
        >
          <ArrowLeft class="w-3.5 h-3.5" />
          <span>Back to Azure Storage Admin</span>
        </RouterLink>

        <div class="flex flex-wrap items-center gap-2.5">
          <h2 class="text-2xl font-bold font-mono tracking-tight text-slate-900 dark:text-slate-100">
            {{ container?.name || 'Loading container...' }}
          </h2>
          <span
            v-if="container"
            :class="[
              'px-2.5 py-0.5 rounded-full text-xs font-semibold border inline-flex items-center gap-1.5',
              accessBadgeClass(container.access_level),
            ]"
          >
            <Lock v-if="container.access_level === 'private'" class="w-3 h-3" />
            <Globe v-else class="w-3 h-3" />
            <span>{{ accessLabel(container.access_level) }}</span>
          </span>
          <span
            :class="[
              'px-2.5 py-0.5 rounded-full text-xs font-semibold border inline-flex items-center gap-1.5',
              store.account.simulate || container?.is_simulated
                ? 'bg-amber-500/10 text-amber-700 dark:text-amber-300 border-amber-500/20'
                : 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 border-emerald-500/20',
            ]"
          >
            {{ store.account.simulate || container?.is_simulated ? 'Sandbox Mode' : 'Live Azure' }}
          </span>
        </div>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <button
          type="button"
          :disabled="loadingListing"
          class="px-3 py-2 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 dark:bg-slate-800 dark:hover:bg-slate-700 dark:text-slate-200 text-xs font-semibold transition-colors inline-flex items-center gap-1.5 disabled:opacity-50"
          @click="loadFolder(currentPrefix)"
        >
          <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin': loadingListing }" />
          <span>Refresh Folder</span>
        </button>

        <button
          type="button"
          :disabled="refreshingStats || !container"
          class="px-3 py-2 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 dark:bg-slate-800 dark:hover:bg-slate-700 dark:text-slate-200 text-xs font-semibold transition-colors inline-flex items-center gap-1.5 disabled:opacity-50"
          @click="handleRefreshStats"
        >
          <BarChart3 class="w-3.5 h-3.5 text-teal-500" />
          <span>{{ refreshingStats ? 'Counting...' : 'Refresh Container Stats' }}</span>
        </button>

        <button
          type="button"
          :disabled="!container"
          class="px-3.5 py-2 rounded-lg bg-slate-900 hover:bg-slate-800 text-white dark:bg-slate-100 dark:hover:bg-white dark:text-slate-950 text-xs font-semibold transition-colors inline-flex items-center gap-1.5 disabled:opacity-50"
          @click="openNewFolderModal"
        >
          <FolderPlus class="w-3.5 h-3.5" />
          <span>New Folder</span>
        </button>

        <button
          type="button"
          :disabled="!container"
          class="px-3.5 py-2 rounded-lg bg-teal-500 hover:bg-teal-600 text-white dark:text-slate-950 text-xs font-semibold transition-colors inline-flex items-center gap-1.5 shadow-sm disabled:opacity-50"
          @click="openUploadModal"
        >
          <Upload class="w-3.5 h-3.5" />
          <span>Upload Files</span>
        </button>
      </div>
    </div>

    <!-- Container Telemetry & Properties Bar -->
    <div
      v-if="container"
      class="bg-white border border-slate-200 dark:bg-slate-900 dark:border-slate-800 rounded-xl p-4 shadow-xs space-y-3"
    >
      <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-4 text-xs">
        <div>
          <span class="text-slate-500 dark:text-slate-400 block">Total Files (Cached)</span>
          <span class="font-mono font-bold text-base text-slate-900 dark:text-slate-100">{{ container.blob_count ?? 0 }}</span>
        </div>
        <div>
          <span class="text-slate-500 dark:text-slate-400 block">Space Used (Cached)</span>
          <span class="font-mono font-bold text-base text-slate-900 dark:text-slate-100">{{ formatBytes(container.total_size_bytes) }}</span>
        </div>
        <div>
          <span class="text-slate-500 dark:text-slate-400 block">Active Scoped Keys</span>
          <span class="font-mono font-bold text-base text-slate-900 dark:text-slate-100">{{ container.active_credentials_count ?? 0 }}</span>
        </div>
        <div>
          <span class="text-slate-500 dark:text-slate-400 block">Lease Status</span>
          <span class="font-mono font-semibold text-slate-800 dark:text-slate-200">
            {{ container.lease_status || 'unlocked' }} ({{ container.lease_state || 'available' }})
          </span>
        </div>
        <div>
          <span class="text-slate-500 dark:text-slate-400 block">Protection</span>
          <span class="font-semibold text-slate-800 dark:text-slate-200">
            {{ container.has_immutability_policy ? 'Immutable' : 'Standard' }}
            {{ container.has_legal_hold ? '• Legal Hold' : '' }}
          </span>
        </div>
        <div>
          <span class="text-slate-500 dark:text-slate-400 block">Encryption Scope</span>
          <span class="font-mono text-slate-700 dark:text-slate-300 truncate block" :title="container.default_encryption_scope">
            {{ container.default_encryption_scope || '$account-encryption-key' }}
          </span>
        </div>
      </div>

      <div class="pt-2 border-t border-slate-100 dark:border-slate-800 flex flex-wrap items-center justify-between gap-2 text-[11px] text-slate-500 dark:text-slate-400">
        <span class="font-mono truncate" :title="container.container_url">URL: {{ container.container_url }}</span>
        <div v-if="container.metadata?.access_tiers && Object.keys(container.metadata.access_tiers).length > 0" class="flex flex-wrap gap-1.5">
          <span
            v-for="(tierInfo, tierName) in container.metadata.access_tiers"
            :key="tierName"
            class="px-2 py-0.5 rounded bg-sky-500/10 text-sky-700 dark:text-sky-300 border border-sky-500/20 font-mono"
          >
            {{ tierName }}: {{ tierInfo.count }} ({{ formatBytes(tierInfo.bytes) }})
          </span>
        </div>
      </div>
    </div>

    <!-- Status Banner -->
    <div
      v-if="banner"
      role="status"
      aria-live="polite"
      :class="[
        'p-4 rounded-xl text-sm flex items-center justify-between gap-3 border',
        banner.type === 'success'
          ? 'bg-emerald-500/10 border-emerald-500/20 text-emerald-700 dark:text-emerald-300'
          : 'bg-rose-500/10 border-rose-500/20 text-rose-700 dark:text-rose-300',
      ]"
    >
      <div class="flex items-center gap-2.5">
        <CheckCircle2 v-if="banner.type === 'success'" class="w-4 h-4 shrink-0 text-emerald-500" />
        <AlertCircle v-else class="w-4 h-4 shrink-0 text-rose-500" />
        <span>{{ banner.message }}</span>
      </div>
      <button type="button" aria-label="Dismiss alert" class="p-1 opacity-70 hover:opacity-100" @click="banner = null">
        <X class="w-4 h-4" />
      </button>
    </div>

    <!-- File Manager Toolbar: Breadcrumbs & Prefix Filter -->
    <div class="bg-white border border-slate-200 dark:bg-slate-900 dark:border-slate-800 rounded-xl p-4 flex flex-col md:flex-row md:items-center md:justify-between gap-3 shadow-xs">
      <!-- Breadcrumbs -->
      <nav aria-label="Container folder breadcrumbs" class="flex flex-wrap items-center gap-1 text-xs font-mono">
        <button
          type="button"
          class="px-2 py-1 rounded hover:bg-slate-100 dark:hover:bg-slate-800 font-semibold text-teal-600 dark:text-teal-400 inline-flex items-center gap-1"
          @click="navigateToPrefix('')"
        >
          <HardDrive class="w-3.5 h-3.5" />
          <span>{{ container?.name || 'root' }}</span>
        </button>

        <template v-for="crumb in breadcrumbs" :key="crumb.prefix">
          <ChevronRight class="w-3.5 h-3.5 text-slate-400" aria-hidden="true" />
          <button
            type="button"
            class="px-2 py-1 rounded hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-700 dark:text-slate-200 font-medium"
            @click="navigateToPrefix(crumb.prefix)"
          >
            {{ crumb.label }}
          </button>
        </template>
      </nav>

      <!-- Prefix Search -->
      <search class="flex items-center gap-2 w-full md:w-80">
        <label for="blob-filter-input" class="sr-only">Filter current folder by prefix</label>
        <input
          id="blob-filter-input"
          v-model="filterQuery"
          type="search"
          placeholder="Filter files or folders..."
          class="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-950 px-3 py-1.5 text-xs text-slate-900 dark:text-slate-100"
        />
      </search>
    </div>

    <!-- File & Folder Listing Table -->
    <div
      tabindex="0"
      role="region"
      aria-labelledby="file-manager-caption"
      class="bg-white border border-slate-200 dark:bg-slate-900 dark:border-slate-800 rounded-xl overflow-x-auto shadow-xs"
    >
      <table class="w-full text-left border-collapse text-sm">
        <caption id="file-manager-caption" class="sr-only">
          Azure Blob Container Files and Folders
        </caption>
        <thead class="bg-slate-50 dark:bg-slate-950/60 border-b border-slate-200 dark:border-slate-800 text-xs uppercase tracking-wider text-slate-500 dark:text-slate-400">
          <tr>
            <th scope="col" class="px-4 py-3 font-semibold">Name</th>
            <th scope="col" class="px-4 py-3 font-semibold">Size</th>
            <th scope="col" class="px-4 py-3 font-semibold">Type / Content-Type</th>
            <th scope="col" class="px-4 py-3 font-semibold">Tier</th>
            <th scope="col" class="px-4 py-3 font-semibold">Last Modified</th>
            <th scope="col" class="px-4 py-3 font-semibold text-right">Actions</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
          <tr v-if="currentPrefix !== ''">
            <td colspan="6" class="px-4 py-2.5 bg-slate-50/50 dark:bg-slate-950/30">
              <button
                type="button"
                class="inline-flex items-center gap-2 text-xs font-mono font-semibold text-slate-600 dark:text-slate-300 hover:text-teal-600 dark:hover:text-teal-400"
                @click="navigateUp"
              >
                <CornerLeftUp class="w-3.5 h-3.5" />
                <span>.. (Up to parent folder)</span>
              </button>
            </td>
          </tr>

          <tr v-if="loadingListing">
            <td colspan="6" class="px-4 py-12 text-center text-xs text-slate-500">
              Loading live Azure container contents...
            </td>
          </tr>

          <tr v-else-if="filteredFolders.length === 0 && filteredFiles.length === 0">
            <td colspan="6" class="px-4 py-12 text-center text-xs text-slate-500 dark:text-slate-400">
              This folder is empty. Upload files or create a subfolder to get started.
            </td>
          </tr>

          <!-- Virtual Folders -->
          <tr
            v-for="folder in filteredFolders"
            :key="folder.prefix"
            class="hover:bg-slate-50/80 dark:hover:bg-slate-800/30 transition-colors cursor-pointer"
            @click="navigateToPrefix(folder.prefix)"
          >
            <th scope="row" class="px-4 py-3 font-medium text-slate-900 dark:text-slate-100">
              <div class="flex items-center gap-2.5">
                <Folder class="w-4 h-4 text-amber-500 shrink-0" />
                <span class="font-mono text-xs font-semibold">{{ folder.name }}/</span>
              </div>
            </th>
            <td class="px-4 py-3 text-xs text-slate-400">—</td>
            <td class="px-4 py-3 text-xs text-slate-500 font-mono">Folder</td>
            <td class="px-4 py-3 text-xs text-slate-400">—</td>
            <td class="px-4 py-3 text-xs text-slate-400">—</td>
            <td class="px-4 py-3 text-right">
              <button
                type="button"
                class="px-2.5 py-1 rounded text-xs font-medium bg-slate-100 hover:bg-slate-200 text-slate-700 dark:bg-slate-800 dark:hover:bg-slate-700 dark:text-slate-200"
                @click.stop="navigateToPrefix(folder.prefix)"
              >
                Open
              </button>
            </td>
          </tr>

          <!-- Files (Blobs) -->
          <tr
            v-for="file in filteredFiles"
            :key="file.path"
            class="hover:bg-slate-50/80 dark:hover:bg-slate-800/30 transition-colors"
          >
            <th scope="row" class="px-4 py-3 font-medium text-slate-900 dark:text-slate-100">
              <div class="flex items-center gap-2.5">
                <FileText class="w-4 h-4 text-teal-500 shrink-0" />
                <span class="font-mono text-xs truncate max-w-md" :title="file.path">{{ file.name }}</span>
              </div>
            </th>
            <td class="px-4 py-3 text-xs font-mono text-slate-700 dark:text-slate-300">
              {{ formatBytes(file.size) }}
            </td>
            <td class="px-4 py-3 text-xs font-mono text-slate-500 dark:text-slate-400">
              <span>{{ file.content_type || 'application/octet-stream' }}</span>
              <span v-if="file.blob_type" class="block text-[10px] text-slate-400">{{ file.blob_type }}</span>
            </td>
            <td class="px-4 py-3 text-xs">
              <span v-if="file.access_tier" class="px-2 py-0.5 rounded bg-sky-500/10 text-sky-700 dark:text-sky-300 border border-sky-500/20 font-mono text-[11px]">
                {{ file.access_tier }}
              </span>
              <span v-else class="text-slate-400">—</span>
            </td>
            <td class="px-4 py-3 text-xs text-slate-600 dark:text-slate-400">
              {{ formatDate(file.last_modified) }}
            </td>
            <td class="px-4 py-3 text-right">
              <div class="inline-flex items-center justify-end gap-1">
                <button
                  type="button"
                  class="p-1.5 rounded hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-500 hover:text-slate-800 dark:text-slate-400 dark:hover:text-slate-200"
                  :aria-label="`Inspect properties of ${file.name}`"
                  title="Blob Properties"
                  @click="openPropertiesModal(file)"
                >
                  <Info class="w-3.5 h-3.5" />
                </button>
                <button
                  type="button"
                  class="p-1.5 rounded hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-500 hover:text-teal-600 dark:text-slate-400 dark:hover:text-teal-300"
                  :aria-label="`Create share SAS URL for ${file.name}`"
                  title="Generate File SAS Link"
                  @click="openBlobSasModal(file)"
                >
                  <Link2 class="w-3.5 h-3.5" />
                </button>
                <button
                  type="button"
                  class="p-1.5 rounded hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-500 hover:text-sky-600 dark:text-slate-400 dark:hover:text-sky-300"
                  :aria-label="`Download ${file.name}`"
                  title="Download"
                  @click="handleDownload(file)"
                >
                  <Download class="w-3.5 h-3.5" />
                </button>
                <button
                  type="button"
                  class="p-1.5 rounded hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-500 hover:text-rose-500 dark:text-slate-400"
                  :aria-label="`Delete ${file.name}`"
                  title="Delete Blob"
                  @click="confirmDeleteBlob(file)"
                >
                  <Trash2 class="w-3.5 h-3.5" />
                </button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>

      <div v-if="nextMarker" class="p-3 border-t border-slate-200 dark:border-slate-800 flex justify-center">
        <button
          type="button"
          :disabled="loadingMore"
          class="px-4 py-2 rounded-lg bg-slate-100 hover:bg-slate-200 dark:bg-slate-800 dark:hover:bg-slate-700 text-xs font-semibold text-slate-700 dark:text-slate-200 disabled:opacity-50"
          @click="loadMore"
        >
          {{ loadingMore ? 'Loading more...' : 'Load More Files' }}
        </button>
      </div>
    </div>

    <!-- Upload Files Modal -->
    <Modal v-model="showUploadModal" title="Upload Files to Container">
      <form id="upload-blob-form" class="space-y-4" @submit.prevent="submitUpload">
        <div v-if="uploadError" role="alert" class="p-3 rounded-lg bg-rose-500/10 border border-rose-500/20 text-xs text-rose-600 dark:text-rose-300">
          {{ uploadError }}
        </div>

        <div>
          <label for="upload-target-prefix" class="block text-xs font-medium text-slate-700 dark:text-slate-300 mb-1">
            Destination Folder Prefix (Optional)
          </label>
          <input
            id="upload-target-prefix"
            v-model="uploadPrefix"
            type="text"
            placeholder="e.g. backups/2026"
            class="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-950 px-3 py-2 text-xs font-mono text-slate-900 dark:text-slate-100"
          />
        </div>

        <div>
          <label for="upload-files-input" class="block text-xs font-medium text-slate-700 dark:text-slate-300 mb-1">
            Select File(s) <span aria-hidden="true" class="text-rose-500">*</span>
          </label>
          <input
            id="upload-files-input"
            ref="fileInputRef"
            type="file"
            multiple
            required
            class="w-full rounded-lg border border-dashed border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-slate-950 p-4 text-xs text-slate-700 dark:text-slate-300"
            @change="onFilesSelected"
          />
          <p v-if="selectedFiles.length > 0" class="text-xs text-slate-500 mt-1.5">
            {{ selectedFiles.length }} file(s) ready to upload.
          </p>
        </div>
      </form>

      <template #footer>
        <button
          type="button"
          class="px-4 py-2 rounded-lg border border-slate-300 dark:border-slate-700 text-xs font-semibold text-slate-700 dark:text-slate-300"
          @click="showUploadModal = false"
        >
          Cancel
        </button>
        <button
          type="submit"
          form="upload-blob-form"
          :disabled="uploading || selectedFiles.length === 0"
          class="px-4 py-2 rounded-lg bg-teal-500 hover:bg-teal-600 text-white dark:text-slate-950 text-xs font-semibold disabled:opacity-50"
        >
          {{ uploading ? 'Uploading...' : 'Upload to Azure' }}
        </button>
      </template>
    </Modal>

    <!-- Create Virtual Folder Modal -->
    <Modal v-model="showNewFolderModal" title="Create Virtual Folder">
      <form id="new-folder-form" class="space-y-4" @submit.prevent="submitCreateFolder">
        <div v-if="folderError" role="alert" class="p-3 rounded-lg bg-rose-500/10 border border-rose-500/20 text-xs text-rose-600 dark:text-rose-300">
          {{ folderError }}
        </div>

        <div>
          <label for="new-folder-name" class="block text-xs font-medium text-slate-700 dark:text-slate-300 mb-1">
            Folder Name <span aria-hidden="true" class="text-rose-500">*</span>
          </label>
          <input
            id="new-folder-name"
            v-model="newFolderName"
            type="text"
            required
            placeholder="e.g. invoices"
            class="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-950 px-3 py-2 text-sm font-mono text-slate-900 dark:text-slate-100"
          />
          <p class="text-[11px] text-slate-500 mt-1">
            Creates a <code class="font-mono">.keep</code> marker inside <code class="font-mono">{{ currentPrefix || '/' }}</code> so the virtual folder persists in Azure.
          </p>
        </div>
      </form>

      <template #footer>
        <button
          type="button"
          class="px-4 py-2 rounded-lg border border-slate-300 dark:border-slate-700 text-xs font-semibold text-slate-700 dark:text-slate-300"
          @click="showNewFolderModal = false"
        >
          Cancel
        </button>
        <button
          type="submit"
          form="new-folder-form"
          :disabled="creatingFolder"
          class="px-4 py-2 rounded-lg bg-teal-500 hover:bg-teal-600 text-white dark:text-slate-950 text-xs font-semibold disabled:opacity-50"
        >
          {{ creatingFolder ? 'Creating...' : 'Create Folder' }}
        </button>
      </template>
    </Modal>

    <!-- Blob Properties Modal -->
    <Modal v-model="showPropertiesModal" :title="`Blob Properties: ${selectedBlob?.name || ''}`">
      <div v-if="loadingProperties" class="py-8 text-center text-xs text-slate-500">
        Fetching Azure blob headers...
      </div>
      <div v-else-if="propertiesError" class="p-3 rounded-lg bg-rose-500/10 border border-rose-500/20 text-xs text-rose-600 dark:text-rose-300">
        {{ propertiesError }}
      </div>
      <div v-else-if="blobProperties" class="space-y-3 text-xs">
        <div class="grid grid-cols-2 gap-3 p-3 rounded-lg bg-slate-50 dark:bg-slate-950/60 border border-slate-200 dark:border-slate-800">
          <div class="col-span-2">
            <span class="text-slate-500 block">Full Blob Path</span>
            <span class="font-mono text-slate-900 dark:text-slate-100 break-all">{{ blobProperties.path }}</span>
          </div>
          <div>
            <span class="text-slate-500 block">Size</span>
            <span class="font-mono font-semibold">{{ formatBytes(blobProperties.size) }} ({{ blobProperties.size }} B)</span>
          </div>
          <div>
            <span class="text-slate-500 block">Content Type</span>
            <span class="font-mono">{{ blobProperties.content_type || '—' }}</span>
          </div>
          <div>
            <span class="text-slate-500 block">Blob Type</span>
            <span class="font-mono">{{ blobProperties.blob_type || '—' }}</span>
          </div>
          <div>
            <span class="text-slate-500 block">Access Tier</span>
            <span class="font-mono">{{ blobProperties.access_tier || '—' }}</span>
          </div>
          <div>
            <span class="text-slate-500 block">Server Encrypted</span>
            <span>{{ blobProperties.server_encrypted ? 'Yes' : 'No' }}</span>
          </div>
          <div>
            <span class="text-slate-500 block">Lease Status</span>
            <span class="font-mono">{{ blobProperties.lease_status || 'unlocked' }}</span>
          </div>
          <div class="col-span-2">
            <span class="text-slate-500 block">ETag</span>
            <span class="font-mono break-all">{{ blobProperties.etag || '—' }}</span>
          </div>
        </div>

        <div v-if="blobProperties.metadata && Object.keys(blobProperties.metadata).length > 0" class="space-y-1.5">
          <h4 class="font-semibold text-slate-800 dark:text-slate-200">Custom Azure Metadata</h4>
          <div class="rounded-lg border border-slate-200 dark:border-slate-800 divide-y divide-slate-100 dark:divide-slate-800">
            <div v-for="(val, key) in blobProperties.metadata" :key="key" class="px-3 py-2 flex justify-between gap-4 font-mono">
              <span class="text-slate-500">{{ key }}</span>
              <span class="text-slate-900 dark:text-slate-100">{{ val }}</span>
            </div>
          </div>
        </div>
      </div>
    </Modal>

    <!-- Share Blob SAS Link Modal -->
    <Modal v-model="showBlobSasModal" :title="`Share File SAS Link: ${selectedBlob?.name || ''}`">
      <div class="space-y-4">
        <div class="flex items-end gap-3">
          <div class="flex-1">
            <label for="blob-sas-ttl" class="block text-xs font-medium text-slate-700 dark:text-slate-300 mb-1">
              Link Validity (Read-Only, Scoped to This Blob)
            </label>
            <select
              id="blob-sas-ttl"
              v-model="blobSasTtl"
              class="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-950 px-3 py-2 text-xs text-slate-900 dark:text-slate-100"
            >
              <option :value="1">1 Hour</option>
              <option :value="6">6 Hours</option>
              <option :value="24">24 Hours</option>
              <option :value="168">7 Days</option>
            </select>
          </div>
          <button
            type="button"
            :disabled="generatingBlobSas"
            class="px-3.5 py-2 rounded-lg bg-teal-500 hover:bg-teal-600 text-white dark:text-slate-950 text-xs font-semibold disabled:opacity-50"
            @click="generateBlobSas"
          >
            {{ generatingBlobSas ? 'Generating...' : 'Generate Link' }}
          </button>
        </div>

        <div v-if="blobSasError" role="alert" class="p-3 rounded-lg bg-rose-500/10 border border-rose-500/20 text-xs text-rose-600">
          {{ blobSasError }}
        </div>

        <div v-if="blobSasResult" class="space-y-2">
          <div class="flex items-center justify-between">
            <span class="text-xs font-semibold text-slate-800 dark:text-slate-200">Temporary Blob SAS URL</span>
            <div class="flex items-center gap-2">
              <span role="status" class="text-[11px] text-emerald-600 dark:text-emerald-400">
                {{ copiedSasUrl ? 'Copied' : '' }}
              </span>
              <button
                type="button"
                aria-label="Copy temporary blob SAS URL"
                class="min-w-6 min-h-6 px-2.5 py-1 rounded bg-slate-100 hover:bg-slate-200 dark:bg-slate-800 dark:hover:bg-slate-700 text-xs font-medium inline-flex items-center gap-1"
                @click="copyBlobSasUrl"
              >
                <Check v-if="copiedSasUrl" class="w-3.5 h-3.5 text-emerald-500" aria-hidden="true" />
                <Copy v-else class="w-3.5 h-3.5" aria-hidden="true" />
                <span>{{ copiedSasUrl ? 'Copied' : 'Copy' }}</span>
              </button>
            </div>
          </div>
          <pre class="p-3 rounded-lg bg-slate-950 text-slate-100 text-xs font-mono overflow-x-auto select-all border border-slate-800"><code>{{ blobSasResult.sas_url }}</code></pre>
          <p class="text-[11px] text-slate-500">
            Scope: <code class="font-mono">sr=b</code> • Permissions: <code class="font-mono">{{ blobSasResult.permissions }}</code> • Expires: {{ formatDate(blobSasResult.expires_at) }}
          </p>
        </div>
      </div>
    </Modal>

    <!-- Delete Blob Confirmation Modal -->
    <Modal v-model="showDeleteBlobModal" title="Delete File from Azure">
      <div class="space-y-2 text-sm">
        <p class="text-slate-700 dark:text-slate-300">
          Delete <code class="font-mono font-bold">{{ deletingBlob?.path }}</code> from <code class="font-mono">{{ container?.name }}</code>?
        </p>
        <p class="text-xs text-rose-600 dark:text-rose-400">
          This permanently deletes the blob on Azure Blob Storage.
        </p>
      </div>

      <template #footer>
        <button
          type="button"
          class="px-4 py-2 rounded-lg border border-slate-300 dark:border-slate-700 text-xs font-semibold text-slate-700 dark:text-slate-300"
          @click="showDeleteBlobModal = false"
        >
          Cancel
        </button>
        <button
          type="button"
          :disabled="deleting"
          class="px-4 py-2 rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-xs font-semibold disabled:opacity-50"
          @click="executeDeleteBlob"
        >
          {{ deleting ? 'Deleting...' : 'Delete File' }}
        </button>
      </template>
    </Modal>
  </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import { useAzureStorageAdminStore } from '@/stores/azureStorageAdmin'
import Modal from '@/components/Modal.vue'
import {
  AlertCircle,
  ArrowLeft,
  BarChart3,
  Check,
  CheckCircle2,
  ChevronRight,
  Copy,
  CornerLeftUp,
  Download,
  FileText,
  Folder,
  FolderPlus,
  Globe,
  HardDrive,
  Info,
  Link2,
  Lock,
  RefreshCw,
  Trash2,
  Upload,
  X,
} from 'lucide-vue-next'

const route = useRoute()
const store = useAzureStorageAdminStore()

const containerId = computed(() => route.params.id)
const container = ref(null)
const currentPrefix = ref('')
const folders = ref([])
const files = ref([])
const nextMarker = ref(null)
const filterQuery = ref('')

const loadingListing = ref(false)
const loadingMore = ref(false)
const refreshingStats = ref(false)
const banner = ref(null)

// Upload state
const showUploadModal = ref(false)
const uploadPrefix = ref('')
const selectedFiles = ref([])
const uploading = ref(false)
const uploadError = ref('')
const fileInputRef = ref(null)

// New Folder state
const showNewFolderModal = ref(false)
const newFolderName = ref('')
const creatingFolder = ref(false)
const folderError = ref('')

// Properties modal
const showPropertiesModal = ref(false)
const selectedBlob = ref(null)
const blobProperties = ref(null)
const loadingProperties = ref(false)
const propertiesError = ref('')

// Blob SAS modal
const showBlobSasModal = ref(false)
const blobSasTtl = ref(1)
const blobSasResult = ref(null)
const generatingBlobSas = ref(false)
const blobSasError = ref('')
const copiedSasUrl = ref(false)

// Delete blob modal
const showDeleteBlobModal = ref(false)
const deletingBlob = ref(null)
const deleting = ref(false)

const breadcrumbs = computed(() => {
  const parts = currentPrefix.value.split('/').filter(Boolean)
  let acc = ''
  return parts.map((label) => {
    acc += `${label}/`
    return { label, prefix: acc }
  })
})

const filteredFolders = computed(() => {
  const q = filterQuery.value.trim().toLowerCase()
  if (!q) {
    return folders.value
  }
  return folders.value.filter((f) => f.name.toLowerCase().includes(q))
})

const filteredFiles = computed(() => {
  const q = filterQuery.value.trim().toLowerCase()
  if (!q) {
    return files.value
  }
  return files.value.filter((f) => f.name.toLowerCase().includes(q))
})

const loadContainer = async () => {
  try {
    container.value = await store.showContainer(containerId.value)
  } catch (err) {
    banner.value = {
      type: 'error',
      message: err.response?.data?.message || 'Failed to load container details.',
    }
  }
}

const loadFolder = async (prefix = '') => {
  loadingListing.value = true
  banner.value = null
  currentPrefix.value = prefix
  filterQuery.value = ''

  try {
    const listing = await store.browseContainer(containerId.value, prefix)
    folders.value = listing.folders || []
    files.value = listing.files || []
    nextMarker.value = listing.next_marker || null
  } catch (err) {
    folders.value = []
    files.value = []
    nextMarker.value = null
    banner.value = {
      type: 'error',
      message: err.response?.data?.message || 'Failed to browse Azure container.',
    }
  } finally {
    loadingListing.value = false
  }
}

const loadMore = async () => {
  if (!nextMarker.value) {
    return
  }
  loadingMore.value = true
  try {
    const listing = await store.browseContainer(containerId.value, currentPrefix.value, nextMarker.value)
    folders.value = [...folders.value, ...(listing.folders || [])]
    files.value = [...files.value, ...(listing.files || [])]
    nextMarker.value = listing.next_marker || null
  } catch (err) {
    banner.value = {
      type: 'error',
      message: err.response?.data?.message || 'Failed to load next page.',
    }
  } finally {
    loadingMore.value = false
  }
}

const navigateToPrefix = (prefix) => {
  loadFolder(prefix)
}

const navigateUp = () => {
  const parts = currentPrefix.value.split('/').filter(Boolean)
  parts.pop()
  loadFolder(parts.length > 0 ? `${parts.join('/')}/` : '')
}

const handleRefreshStats = async () => {
  refreshingStats.value = true
  try {
    const updated = await store.refreshContainerStats(containerId.value)
    if (updated) {
      container.value = updated
      banner.value = { type: 'success', message: `Refreshed file count and storage size for ${updated.name}.` }
    } else if (store.banner) {
      banner.value = { type: 'error', message: store.banner.message }
    }
  } finally {
    refreshingStats.value = false
  }
}

const openUploadModal = () => {
  uploadPrefix.value = currentPrefix.value.replace(/\/$/, '')
  selectedFiles.value = []
  uploadError.value = ''
  if (fileInputRef.value) {
    fileInputRef.value.value = ''
  }
  showUploadModal.value = true
}

const onFilesSelected = (event) => {
  selectedFiles.value = Array.from(event.target.files || [])
}

const submitUpload = async () => {
  if (selectedFiles.value.length === 0) {
    return
  }
  uploading.value = true
  uploadError.value = ''

  try {
    for (const file of selectedFiles.value) {
      await store.uploadBlob(containerId.value, file, uploadPrefix.value)
    }
    showUploadModal.value = false
    banner.value = { type: 'success', message: `Uploaded ${selectedFiles.value.length} file(s) to Azure.` }
    await loadFolder(currentPrefix.value)
  } catch (err) {
    uploadError.value = err.response?.data?.message || 'Upload failed.'
  } finally {
    uploading.value = false
  }
}

const openNewFolderModal = () => {
  newFolderName.value = ''
  folderError.value = ''
  showNewFolderModal.value = true
}

const submitCreateFolder = async () => {
  if (!newFolderName.value.trim()) {
    return
  }
  creatingFolder.value = true
  folderError.value = ''

  try {
    const res = await store.createFolder(containerId.value, newFolderName.value.trim(), currentPrefix.value)
    showNewFolderModal.value = false
    banner.value = { type: 'success', message: res.message }
    await loadFolder(currentPrefix.value)
  } catch (err) {
    folderError.value = err.response?.data?.message || 'Failed to create folder.'
  } finally {
    creatingFolder.value = false
  }
}

const openPropertiesModal = async (file) => {
  selectedBlob.value = file
  blobProperties.value = null
  propertiesError.value = ''
  loadingProperties.value = true
  showPropertiesModal.value = true

  try {
    blobProperties.value = await store.fetchBlobProperties(containerId.value, file.path)
  } catch (err) {
    propertiesError.value = err.response?.data?.message || 'Failed to fetch blob properties.'
  } finally {
    loadingProperties.value = false
  }
}

const openBlobSasModal = (file) => {
  selectedBlob.value = file
  blobSasTtl.value = 1
  blobSasResult.value = null
  blobSasError.value = ''
  copiedSasUrl.value = false
  showBlobSasModal.value = true
  generateBlobSas()
}

const generateBlobSas = async () => {
  if (!selectedBlob.value) {
    return
  }
  generatingBlobSas.value = true
  blobSasError.value = ''
  try {
    blobSasResult.value = await store.issueBlobSas(containerId.value, selectedBlob.value.path, blobSasTtl.value, 'r')
  } catch (err) {
    blobSasError.value = err.response?.data?.message || 'Failed to generate blob SAS URL.'
  } finally {
    generatingBlobSas.value = false
  }
}

const copyBlobSasUrl = async () => {
  if (!blobSasResult.value?.sas_url) {
    return
  }
  try {
    await navigator.clipboard.writeText(blobSasResult.value.sas_url)
    copiedSasUrl.value = true
    setTimeout(() => {
      copiedSasUrl.value = false
    }, 2000)
  } catch {
    copiedSasUrl.value = false
  }
}

const handleDownload = async (file) => {
  try {
    await store.downloadBlob(containerId.value, file.path)
  } catch (err) {
    banner.value = {
      type: 'error',
      message: err.response?.data?.message || 'Failed to download blob.',
    }
  }
}

const confirmDeleteBlob = (file) => {
  deletingBlob.value = file
  showDeleteBlobModal.value = true
}

const executeDeleteBlob = async () => {
  if (!deletingBlob.value) {
    return
  }
  deleting.value = true
  try {
    const res = await store.deleteBlob(containerId.value, deletingBlob.value.path)
    showDeleteBlobModal.value = false
    banner.value = { type: 'success', message: res.message }
    await loadFolder(currentPrefix.value)
  } catch (err) {
    showDeleteBlobModal.value = false
    banner.value = {
      type: 'error',
      message: err.response?.data?.message || 'Failed to delete blob.',
    }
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

onMounted(async () => {
  await loadContainer()
  await loadFolder('')
})
</script>
