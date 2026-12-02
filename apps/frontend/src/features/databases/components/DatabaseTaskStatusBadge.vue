<script setup lang="ts">
import StatusBadge from '@/components/common/StatusBadge.vue'
import type { DatabaseTaskStatus } from '@/features/databases/managementTypes'
import { DeploymentStatus } from '@/types'

defineProps<{ status: DatabaseTaskStatus }>()

const DEPLOYMENT_EQUIVALENT: Record<DatabaseTaskStatus, DeploymentStatus> = {
  pending: DeploymentStatus.Pending,
  running: DeploymentStatus.Running,
  succeeded: DeploymentStatus.Succeeded,
  failed: DeploymentStatus.Failed,
}
</script>

<template>
  <StatusBadge :status="DEPLOYMENT_EQUIVALENT[status]" type="deployment" />
</template>
