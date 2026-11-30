<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import {
    LayoutDashboard,
    FilePen,
    Files,
    Users,
    FolderOpen,
    Clock,
    UserCheck,
    Building2,
    Package,
    Wallet,
    Banknote,
    Store,
    ClipboardCheck,
    SquareKanban,
    HardDrive,
    Megaphone,
    Send,
} from 'lucide-vue-next';
import { computed } from 'vue';
import NavMain from '@/components/NavMain.vue';
import {
    Sidebar,
    SidebarContent,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { toUrl } from '@/lib/utils';
import {
    dashboard as dashboardRoute,
    departments as departmentsRoute,
    logs as logsRoute,
    myApprovals as myApprovalsRoute,
    projects as projectsRoute,
    registrations as registrationsRoute,
    requests as requestsRoute,
    suppliers as suppliersRoute,
    systemLogs as systemLogsRoute,
    users as usersRoute,
} from '@/routes';
import { edit as backupsRoute } from '@/routes/backups';
import { index as broadcastsRoute } from '@/routes/broadcasts';
import { requests as financeRequestsRoute } from '@/routes/finance';
import { edit as infrastructureRoute } from '@/routes/infrastructure';
import { index as requestDraftsRoute } from '@/routes/request-drafts';
import {
    dashboard as supplyDashboardRoute,
    requests as supplyRequestsRoute,
} from '@/routes/supply';
import { edit as telegramSettingsRoute } from '@/routes/telegram-settings';
import type { BreadcrumbItem, NavItem, NavigationCounts } from '@/types';
import AppLogo from './AppLogo.vue';

const props = withDefaults(
    defineProps<{
        // The page's breadcrumb trail: pages without their own menu item
        // highlight the section the trail leads to.
        breadcrumbs?: BreadcrumbItem[];
    }>(),
    { breadcrumbs: () => [] },
);

const page = usePage();
const approvalInterface = computed(() => !/^\/tracker(?:\/|$)/.test(page.url));
// Desktop: the menu becomes a rounded card matching the content card of the
// inset layout. The mobile sheet has no such child, so it is unaffected.
const approvalPanelClass =
    '*:data-[sidebar=sidebar]:overflow-hidden *:data-[sidebar=sidebar]:rounded-xl *:data-[sidebar=sidebar]:bg-background *:data-[sidebar=sidebar]:shadow-sm';
const userRole = computed(
    () => (page.props.auth as any)?.user?.role ?? 'admin',
);

const canViewApprovalDashboard = computed(
    () => (page.props.auth as any)?.user?.can_view_approval_dashboard ?? false,
);

// The request section every role with the approval dashboard sees. «Обзор»
// is the home page above the groups; the work lists go from one's own
// requests to one's decisions to everything visible.
const requestNavItems: NavItem[] = [
    { title: 'Обзор', href: dashboardRoute().url, icon: LayoutDashboard },
    {
        title: 'На согласование',
        href: myApprovalsRoute().url,
        icon: ClipboardCheck,
    },
    { title: 'Все заявки', href: requestsRoute().url, icon: Files },
];

const adminNavItems: NavItem[] = [
    ...requestNavItems,
    {
        title: 'Запросы доступа',
        href: registrationsRoute().url,
        icon: UserCheck,
    },
    {
        title: 'Пользователи',
        href: usersRoute().url,
        icon: Users,
    },
    {
        title: 'Поставщики',
        href: suppliersRoute().url,
        icon: Store,
    },
    {
        title: 'Департаменты',
        href: departmentsRoute().url,
        icon: Building2,
    },
    {
        title: 'Проекты',
        href: projectsRoute().url,
        icon: FolderOpen,
    },
    {
        title: 'Логи',
        href: logsRoute().url,
        icon: Clock,
    },
    {
        title: 'Рассылка',
        href: broadcastsRoute().url,
        icon: Megaphone,
    },
];

const supplyNavItems: NavItem[] = [
    {
        title: 'Обзор снабжения',
        href: supplyDashboardRoute().url,
        icon: LayoutDashboard,
    },
    {
        title: 'Очередь снабжения',
        href: supplyRequestsRoute().url,
        icon: Package,
    },
];

const mainNavItems = computed<NavItem[]>(() => {
    const role = userRole.value;
    const adminItems = adminNavItems.map((item) =>
        item.href === logsRoute().url
            ? {
                  ...item,
                  isActive: [
                      logsRoute().url,
                      systemLogsRoute().url,
                      infrastructureRoute('logging').url,
                  ].includes(page.url.split('?')[0]),
              }
            : item,
    );

    if (role === 'superadmin') {
        return [
            ...adminItems,
            {
                title: 'Резервные копии',
                href: backupsRoute().url,
                icon: HardDrive,
                isActive: [
                    backupsRoute().url,
                    infrastructureRoute('remote').url,
                ].includes(page.url.split('?')[0]),
            },
            {
                title: 'Telegram',
                href: telegramSettingsRoute().url,
                icon: Send,
            },
            ...supplyNavItems,
            {
                title: 'Оплаты',
                href: financeRequestsRoute().url,
                icon: Banknote,
            },
        ];
    }

    if (role === 'admin') {
        return [
            ...adminItems,
            {
                title: 'Оплаты',
                href: financeRequestsRoute().url,
                icon: Banknote,
            },
        ];
    }

    if (role === 'supplier') {
        return [
            ...supplyNavItems,
            {
                title: 'Поставщики',
                href: suppliersRoute().url,
                icon: Store,
            },
            ...(canViewApprovalDashboard.value ? requestNavItems : []),
        ];
    }

    // accountant / treasurer can see dashboard + requests + finance panel
    if (role === 'accountant' || role === 'treasurer') {
        return [
            ...requestNavItems,
            {
                title: 'Оплаты',
                href: financeRequestsRoute().url,
                icon: role === 'accountant' ? Wallet : Banknote,
            },
        ];
    }

    if (!canViewApprovalDashboard.value) return [];

    // The server scopes visible requests and actions for each approved user;
    // only approvers have their own approval queue.
    return role === 'approver'
        ? requestNavItems
        : requestNavItems.filter(
              (item) => item.href !== myApprovalsRoute().url,
          );
});

const { isCurrentUrl } = useCurrentUrl();

const groupedNavigation = computed(() => {
    const counts = page.props.navigationCounts as NavigationCounts | undefined;
    const items: NavItem[] = [
        // Every signed-in user prepares requests, whatever else they see.
        {
            title: 'Мои заявки',
            href: requestDraftsRoute().url,
            icon: FilePen,
        },
        ...mainNavItems.value,
    ].map((item) => ({
        ...item,
        count:
            item.href === myApprovalsRoute().url
                ? counts?.approvals
                : item.href === registrationsRoute().url
                  ? counts?.registrations
                  : undefined,
    }));
    // A page without its own menu item (a request card, a draft) highlights
    // the section its breadcrumb trail leads to, deepest crumb first.
    const exact = items.some(
        (item) => item.isActive ?? isCurrentUrl(item.href),
    );
    const trailPaths = props.breadcrumbs
        .map((crumb) => toUrl(crumb.href).split('?')[0])
        .reverse();
    const section = exact
        ? undefined
        : trailPaths.find((path) =>
              items.some((item) => isCurrentUrl(item.href, path)),
          );
    const highlighted = items.map((item) => ({
        ...item,
        isActive:
            item.isActive ??
            (isCurrentUrl(item.href) ||
                (section !== undefined && isCurrentUrl(item.href, section))),
    }));
    const work = [
        requestDraftsRoute().url,
        myApprovalsRoute().url,
        requestsRoute().url,
    ];
    const administration = [
        telegramSettingsRoute().url,
        usersRoute().url,
        registrationsRoute().url,
        logsRoute().url,
        broadcastsRoute().url,
        backupsRoute().url,
    ];
    const directories = [
        suppliersRoute().url,
        departmentsRoute().url,
        projectsRoute().url,
    ];
    return [
        {
            key: 'home',
            title: undefined,
            items: highlighted.filter((i) => i.href === dashboardRoute().url),
        },
        {
            key: 'work',
            title: 'Работа',
            items: highlighted.filter((i) => work.includes(String(i.href))),
        },
        {
            key: 'supply',
            title: 'Снабжение',
            items: highlighted.filter((i) =>
                String(i.href).startsWith(supplyDashboardRoute().url),
            ),
        },
        {
            key: 'finance',
            title: 'Оплаты',
            items: highlighted.filter((i) =>
                String(i.href).startsWith('/finance'),
            ),
        },
        {
            key: 'directories',
            title: 'Справочники',
            items: highlighted.filter((i) =>
                directories.includes(String(i.href)),
            ),
        },
        {
            key: 'administration',
            title: 'Администрирование',
            items: highlighted.filter((i) =>
                administration.includes(String(i.href)),
            ),
        },
    ].filter((g) => g.items.length);
});

const dashboardHref = computed(() => {
    return userRole.value === 'supplier'
        ? supplyDashboardRoute().url
        : canViewApprovalDashboard.value
          ? dashboardRoute().url
          : requestDraftsRoute().url;
});

const hasTrackerAccess = computed(
    () => (page.props.auth as any)?.user?.tracker?.has_access ?? false,
);
</script>

<template>
    <Sidebar
        collapsible="icon"
        variant="inset"
        :class="approvalInterface ? approvalPanelClass : undefined"
        :mobile-title="approvalInterface ? 'Навигация' : undefined"
        :mobile-description="
            approvalInterface ? 'Разделы системы согласования.' : undefined
        "
    >
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="dashboardHref">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <NavMain
                v-for="group in groupedNavigation"
                :key="group.key"
                :title="group.title"
                :items="group.items"
            />

            <SidebarMenu v-if="hasTrackerAccess" class="mt-auto">
                <SidebarMenuItem>
                    <SidebarMenuButton as-child>
                        <Link href="/tracker">
                            <SquareKanban />
                            <span>Task Tracker</span>
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarContent>
    </Sidebar>
    <slot />
</template>
