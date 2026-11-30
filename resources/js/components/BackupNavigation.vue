<script setup lang="ts">
import SectionTabs from '@/components/patterns/SectionTabs.vue';
import { edit as backupsRoute } from '@/routes/backups';
import { edit as infrastructureRoute } from '@/routes/infrastructure';

const items = [
    { title: 'Расписание и хранение', href: backupsRoute().url },
    { title: 'Nextcloud / WebDAV', href: infrastructureRoute('remote').url },
];
</script>

<template>
    <SectionTabs label="Резервные копии" :items="items" />
</template>
