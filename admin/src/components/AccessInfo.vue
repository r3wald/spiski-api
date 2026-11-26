<script setup lang="ts">
import type { AdminList } from '../api'

// Geteilt = mindestens ein Mitglied. Zugriff haben Besitzer + Mitglieder. Die
// Codes der Einladungen kommen nie an, nur wie viele offen sind.
defineProps<{ list: Pick<AdminList, 'memberCount' | 'userCount' | 'openInvites'> }>()
</script>

<template>
  <span v-if="list.memberCount > 0">
    <span class="tag shared">geteilt</span> <strong>{{ list.userCount }} Nutzer</strong>
    <span class="sub">
      Besitzer + {{ list.memberCount }} {{ list.memberCount === 1 ? 'Mitglied' : 'Mitglieder'
      }}<template v-if="list.openInvites > 0"> · {{ list.openInvites }} offen</template>
    </span>
  </span>
  <span v-else-if="list.openInvites > 0" class="muted-inline"
    >{{ list.openInvites === 1 ? 'Einladung' : list.openInvites + ' Einladungen' }} offen, noch niemand
    beigetreten</span
  >
  <span v-else class="muted-inline">nicht geteilt</span>
</template>
