<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import {
    FolderKanban,
    Kanban,
    LayoutGrid,
    MessageSquareWarning,
    Plus,
    Search,
    Ticket,
} from '@lucide/vue';
import { computed, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppLogo from '@/components/AppLogo.vue';
import NavCategories from '@/components/NavCategories.vue';
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import NewIssueDialog from '@/components/NewIssueDialog.vue';
import OrganizationSwitcher from '@/components/OrganizationSwitcher.vue';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { useCommandPalette } from '@/composables/useCommandPalette';
import { useSnag } from '@/composables/useSnag';
import { dashboard } from '@/routes';
import { board as issuesBoard, index as issuesIndex } from '@/routes/issues';
import { index as projectsIndex } from '@/routes/projects';
import type { NavItem, Project, SidebarCategories } from '@/types';

const { show: showCommandPalette } = useCommandPalette();
const { ready: snagReady, open: openSnag } = useSnag();
const { t } = useI18n();
const page = usePage();
const { setOpenMobile } = useSidebar();

// On phones the sidebar is a sheet over the page, so leaving it open after a
// tap hides the page that just loaded, or the dialog that just opened.
onUnmounted(router.on('navigate', () => setOpenMobile(false)));

function closeMobileThen(action: () => void): void {
    setOpenMobile(false);
    action();
}
const categories = computed<SidebarCategories>(
    () =>
        page.props.sidebarCategories ?? {
            recent: [],
            tree: [],
            uncategorized: [],
        },
);

const newIssueOpen = ref(false);
const newIssueProjects = computed<Pick<Project, 'id' | 'key' | 'name'>[]>(
    () => page.props.newIssueProjects ?? [],
);
const currentProjectId = computed<number | null>(
    () => page.props.currentProjectId ?? null,
);

const mainNavItems = computed<NavItem[]>(() => [
    {
        title: t('nav.dashboard'),
        href: dashboard(),
        icon: LayoutGrid,
    },
    {
        title: t('nav.allIssues'),
        href: issuesIndex(),
        icon: Ticket,
    },
    {
        title: t('nav.board'),
        href: issuesBoard(),
        icon: Kanban,
    },
    {
        title: t('nav.projects'),
        href: projectsIndex(),
        icon: FolderKanban,
    },
]);
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="dashboard()">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
                <SidebarMenuItem>
                    <OrganizationSwitcher />
                </SidebarMenuItem>
                <SidebarMenuItem>
                    <SidebarMenuButton
                        class="bg-primary font-medium text-primary-foreground hover:bg-primary/90 hover:text-primary-foreground active:bg-primary/90 active:text-primary-foreground"
                        @click="closeMobileThen(() => (newIssueOpen = true))"
                    >
                        <Plus />
                        <span>{{ $t('nav.newIssue') }}</span>
                    </SidebarMenuButton>
                </SidebarMenuItem>
                <SidebarMenuItem>
                    <SidebarMenuButton
                        class="text-muted-foreground"
                        @click="closeMobileThen(showCommandPalette)"
                    >
                        <Search />
                        <span>{{ $t('nav.search') }}</span>
                        <kbd
                            class="ml-auto text-xs tracking-widest text-muted-foreground group-data-[collapsible=icon]:hidden"
                        >
                            ⌘K
                        </kbd>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <NavMain :items="mainNavItems" />
            <NavCategories :categories="categories" />
        </SidebarContent>

        <SidebarFooter>
            <SidebarMenu v-if="snagReady">
                <SidebarMenuItem>
                    <SidebarMenuButton
                        class="text-neutral-600 hover:text-neutral-800 dark:text-neutral-300 dark:hover:text-neutral-100"
                        @click="closeMobileThen(openSnag)"
                    >
                        <MessageSquareWarning />
                        <span>{{ $t('nav.reportProblem') }}</span>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
            <NavUser />
        </SidebarFooter>
    </Sidebar>

    <NewIssueDialog
        v-model:open="newIssueOpen"
        :projects="newIssueProjects"
        :default-project-id="currentProjectId"
    />

    <slot />
</template>
