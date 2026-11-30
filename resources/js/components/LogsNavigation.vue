<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import SectionTabs from '@/components/patterns/SectionTabs.vue';
import { logs as logsRoute, systemLogs as systemLogsRoute } from '@/routes';
import { edit as infrastructureRoute } from '@/routes/infrastructure';

const page = usePage();
const items = computed(() => [
    { title: 'Согласования', href: logsRoute().url },
    { title: 'Системные логи', href: systemLogsRoute().url },
    ...(page.props.auth.user.role === 'superadmin'
        ? [
              {
                  title: 'Настройки и Sentry',
                  href: infrastructureRoute('logging').url,
              },
          ]
        : []),
]);
</script>

<template>
    <SectionTabs label="Логи" :items="items" />
</template>
