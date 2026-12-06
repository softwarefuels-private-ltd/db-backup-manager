import { defineStore } from 'pinia'
import client from '@/api/client'

export const useAzureStorageAdminStore = defineStore('azureStorageAdmin', {
  state: () => ({
    account: {
      account_name: '',
      has_account_key: false,
      masked_key: null,
      key_is_valid_base64: false,
      default_container: null,
      base_url: '',
      api_version: '2020-10-02',
      simulate: false,
    },
    stats: {
      total_containers: 0,
      public_containers: 0,
      private_containers: 0,
      total_blobs: 0,
      total_storage_bytes: 0,
      active_credentials: 0,
      policy_backed_credentials: 0,
      inactive_credentials: 0,
    },
    containers: [],
    credentials: [],
    loading: false,
    testingConnection: false,
    syncing: false,
    refreshingContainerId: null,
    banner: null,
  }),

  actions: {
    clearBanner() {
      this.banner = null
    },

    setBanner(type, message, offerSandbox = false) {
      this.banner = { type, message, offerSandbox }
    },

    async fetchOverview() {
      this.loading = true
      try {
        const { data } = await client.get('/admin/azure-storage/overview')
        this.account = data.account
        this.stats = data.stats
        this.containers = data.containers
        this.credentials = data.credentials
      } catch (err) {
        this.setBanner('error', err.response?.data?.message || 'Failed to load Azure Storage admin overview.')
      } finally {
        this.loading = false
      }
    },

    async testConnection() {
      this.testingConnection = true
      this.clearBanner()
      try {
        const { data } = await client.post('/admin/azure-storage/test-connection')
        this.setBanner('success', data.message)
        return data
      } catch (err) {
        const msg = err.response?.data?.message || 'Azure connection test failed.'
        this.setBanner('error', msg, !this.account.simulate)
        return null
      } finally {
        this.testingConnection = false
      }
    },

    async setSimulateMode(simulate) {
      this.clearBanner()
      try {
        const { data } = await client.post('/admin/azure-storage/mode', { simulate })
        this.account = data.account
        this.setBanner('info', data.message)
        await this.fetchOverview()
      } catch (err) {
        this.setBanner('error', err.response?.data?.message || 'Failed to switch Azure mode.')
      }
    },

    async syncContainers() {
      this.syncing = true
      this.clearBanner()
      try {
        await client.get('/admin/azure-storage/containers', { params: { sync: 1 } })
        await this.fetchOverview()
        this.setBanner('success', this.account.simulate
          ? 'Refreshed simulated containers.'
          : 'Synced live containers from Azure Blob Storage.')
      } catch (err) {
        const msg = err.response?.data?.message || 'Failed to sync containers from Azure.'
        this.setBanner('error', msg, !this.account.simulate)
      } finally {
        this.syncing = false
      }
    },

    async createContainer(payload) {
      const { data } = await client.post('/admin/azure-storage/containers', payload)
      await this.fetchOverview()
      this.setBanner('success', data.message)
      return data.container
    },

    async updateContainerAccess(containerId, accessLevel) {
      const { data } = await client.patch(`/admin/azure-storage/containers/${containerId}/access`, {
        access_level: accessLevel,
      })
      await this.fetchOverview()
      this.setBanner('success', data.message)
      return data.container
    },

    async fetchContainerBlobs(containerId) {
      const { data } = await client.get(`/admin/azure-storage/containers/${containerId}/blobs`)
      return data.blobs
    },

    async showContainer(containerId) {
      const { data } = await client.get(`/admin/azure-storage/containers/${containerId}`)
      this.account = data.account
      return data.container
    },

    async browseContainer(containerId, prefix = '', marker = null) {
      const params = { limit: 100 }
      if (prefix) {
        params.prefix = prefix
      }
      if (marker) {
        params.marker = marker
      }
      const { data } = await client.get(`/admin/azure-storage/containers/${containerId}/browse`, { params })
      return data.listing
    },

    async uploadBlob(containerId, file, prefix = '') {
      const formData = new FormData()
      formData.append('file', file)
      if (prefix) {
        formData.append('prefix', prefix)
      }
      const { data } = await client.post(`/admin/azure-storage/containers/${containerId}/blobs/upload`, formData, {
        headers: { 'Content-Type': 'multipart/form-data' },
      })
      return data
    },

    async createFolder(containerId, folder, prefix = '') {
      const { data } = await client.post(`/admin/azure-storage/containers/${containerId}/blobs/folder`, {
        folder,
        prefix,
      })
      return data
    },

    async fetchBlobProperties(containerId, path) {
      const { data } = await client.get(`/admin/azure-storage/containers/${containerId}/blobs/properties`, {
        params: { path },
      })
      return data.properties
    },

    async downloadBlob(containerId, path) {
      const response = await client.get(`/admin/azure-storage/containers/${containerId}/blobs/download`, {
        params: { path },
        responseType: 'blob',
      })
      const blobUrl = URL.createObjectURL(response.data)
      const link = document.createElement('a')
      link.href = blobUrl
      link.download = path.split('/').pop() || 'download'
      document.body.appendChild(link)
      link.click()
      link.remove()
      URL.revokeObjectURL(blobUrl)
    },

    async issueBlobSas(containerId, path, ttlHours = 1, permissions = 'r') {
      const { data } = await client.post(`/admin/azure-storage/containers/${containerId}/blobs/sas`, {
        path,
        ttl_hours: ttlHours,
        permissions,
      })
      return data.sas
    },

    async deleteBlob(containerId, path) {
      const { data } = await client.delete(`/admin/azure-storage/containers/${containerId}/blobs`, {
        data: { path },
      })
      return data
    },

    async refreshContainerStats(containerId) {
      this.refreshingContainerId = containerId
      try {
        const { data } = await client.post(`/admin/azure-storage/containers/${containerId}/refresh-stats`)
        await this.fetchOverview()
        this.setBanner('success', data.message)
        return data.container
      } catch (err) {
        const msg = err.response?.data?.message || 'Failed to refresh container metrics.'
        this.setBanner('error', msg, !this.account.simulate)
        return null
      } finally {
        this.refreshingContainerId = null
      }
    },

    async deleteContainer(containerId) {
      const { data } = await client.delete(`/admin/azure-storage/containers/${containerId}`)
      await this.fetchOverview()
      this.setBanner('success', data.message)
    },

    async issueCredential(payload) {
      const { data } = await client.post('/admin/azure-storage/credentials', payload)
      await this.fetchOverview()
      this.setBanner('success', data.message)
      return data
    },

    async revealCredentialSecret(credentialId) {
      const { data } = await client.get(`/admin/azure-storage/credentials/${credentialId}/secret`)
      return data.secrets
    },

    async verifyCredential(credentialId) {
      try {
        const { data } = await client.post(`/admin/azure-storage/credentials/${credentialId}/verify`)
        this.setBanner('success', data.message)
        return data
      } catch (err) {
        this.setBanner('error', err.response?.data?.message || 'Credential verification failed.')
        return null
      }
    },

    async revokeCredential(credentialId) {
      const { data } = await client.post(`/admin/azure-storage/credentials/${credentialId}/revoke`)
      await this.fetchOverview()
      this.setBanner('success', data.message)
      return data.credential
    },

    async deleteCredential(credentialId) {
      const { data } = await client.delete(`/admin/azure-storage/credentials/${credentialId}`)
      await this.fetchOverview()
      this.setBanner('success', data.message)
    },
  },
})
