<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import {
    Building2,
    History,
    ExternalLink,
    FileText,
    LayoutGrid,
    Images,
    Settings2,
    Search,
    ShieldCheck,
    Users,
    X,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { index as activityIndex } from '@/actions/App/Http/Controllers/ActivityController';
import { index as mediaIndex } from '@/actions/App/Http/Controllers/MediaController';
import PageController from '@/actions/App/Http/Controllers/PageController';
import RoleController from '@/actions/App/Http/Controllers/RoleController';
import { index as stationAdministrationIndex } from '@/actions/App/Http/Controllers/StationAdministrationController';
import { switchMethod } from '@/actions/App/Http/Controllers/StationController';
import UserController from '@/actions/App/Http/Controllers/UserController';
import AppLogo from '@/components/AppLogo.vue';
import NavFooter from '@/components/NavFooter.vue';
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import { Button } from '@/components/ui/button';
import { NativeSelect } from '@/components/ui/native-select';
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
import { dashboard } from '@/routes';
import { edit as editSeo } from '@/routes/seo';
import { edit as editProfile } from '@/routes/profile';
import { materialNavigationIcon } from '@/lib/materialNavigationIcons';
import type { MaterialNavItem, NavItem } from '@/types';

const page = usePage();
const { isMobile, setOpenMobile } = useSidebar();
watch(
    () => page.url,
    () => setOpenMobile(false),
);
const auth = computed(() => page.props.auth);
const stations = computed(() => page.props.auth.stations ?? []);
const activeStation = computed(() => page.props.auth.activeStation);
const stationCreateUrl = computed(
    () => page.props.navigation.stationCreateUrl ?? null,
);

function materialItems(group: MaterialNavItem['group']): NavItem[] {
    return (page.props.navigation.material ?? [])
        .filter((item) => item.group === group)
        .map((item) => ({
            title: item.title,
            href: item.href,
            icon: materialNavigationIcon(item.icon),
        }));
}

const selectedStationId = ref<number | undefined>(activeStation.value?.id);
watch(
    () => activeStation.value?.id,
    (stationId) => {
        selectedStationId.value = stationId;
    },
);

function changeStation(stationId: number) {
    selectedStationId.value = stationId;

    if (stationId === activeStation.value?.id) {
        return;
    }

    router.post(
        switchMethod(stationId).url,
        {},
        {
            // A refused switch keeps the current station: show it again instead of the one that was picked.
            onFinish: () => {
                selectedStationId.value = activeStation.value?.id;
            },
        },
    );
}

const workspaceItems = computed<NavItem[]>(() => [
    {
        title: 'Tableau de bord',
        href: dashboard(),
        icon: LayoutGrid,
    },
    ...materialItems('workspace'),
    ...(page.props.auth.can.viewActivity
        ? [
              {
                  title: 'Journal d’activité',
                  href: activityIndex(),
                  icon: History,
              },
          ]
        : []),
    ...(page.props.auth.can.manageMedia
        ? [{ title: 'Médiathèque', href: mediaIndex(), icon: Images }]
        : []),
    ...page.props.navigation.resources.map((resource) => ({
        title: resource.title,
        href: resource.url,
        icon: FileText,
    })),
    ...(page.props.auth.can.managePages
        ? [
              {
                  title: 'Pages',
                  href: PageController.index(),
                  icon: FileText,
              },
          ]
        : []),
    ...(page.props.features.public_site &&
    page.props.auth.can.manageApplicationSettings
        ? [{ title: 'Référencement SEO', href: editSeo(), icon: Search }]
        : []),
]);

const administrationItems = computed<NavItem[]>(() => [
    ...materialItems('administration'),
    ...(page.props.auth.can.administerStations
        ? [
              {
                  title: 'Stations',
                  href: stationAdministrationIndex(),
                  icon: Building2,
              },
          ]
        : []),
    ...(page.props.auth.can.manageUsers
        ? [
              {
                  title: 'Utilisateurs',
                  href: UserController.index(),
                  icon: Users,
              },
          ]
        : []),
    ...(page.props.auth.can.manageRoles
        ? [
              {
                  title: 'Rôles',
                  href: RoleController.index(),
                  icon: ShieldCheck,
              },
          ]
        : []),
]);

const footerNavItems = computed<NavItem[]>(() =>
    page.props.navigation.sidebarFooterLinks.map((link) => {
        const isExternal = /^https?:\/\//i.test(link.url);

        return {
            title: link.title,
            href: link.url,
            icon: isExternal ? ExternalLink : undefined,
            isExternal,
        };
    }),
);

const settingsItems = computed<NavItem[]>(() => [
    {
        title: 'Paramètres',
        href: editProfile(),
        icon: Settings2,
        isActive: page.component.startsWith('settings/'),
    },
]);
</script>

<template>
    <Sidebar
        collapsible="icon"
        variant="sidebar"
        class="admin-navigation border-0"
    >
        <div
            class="admin-sidebar-body flex h-full flex-col [@media(max-height:700px)]:overflow-y-auto"
        >
            <SidebarHeader
                class="relative px-3 pt-6 pb-2 group-data-[collapsible=icon]:px-2"
            >
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton
                            size="lg"
                            class="admin-brand h-14"
                            as-child
                        >
                            <Link :href="dashboard()">
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
                <Button
                    v-if="isMobile"
                    variant="ghost"
                    size="icon"
                    class="text-sidebar-foreground hover:bg-sidebar-accent hover:text-sidebar-foreground absolute top-8 right-4"
                    aria-label="Fermer la navigation"
                    @click="setOpenMobile(false)"
                    ><X class="size-4"
                /></Button>
                <label
                    v-if="stations.length"
                    class="mt-2 block px-2 group-data-[collapsible=icon]:hidden"
                >
                    <span class="sr-only">Station active</span>
                    <NativeSelect
                        class="bg-sidebar-accent text-sidebar-foreground border-sidebar-border focus-visible:ring-sidebar-ring min-h-11 rounded-lg text-base text-white md:min-h-9 md:text-sm"
                        data-test="station-switcher"
                        :model-value="selectedStationId"
                        @update:model-value="changeStation"
                    >
                        <option
                            v-for="station in stations"
                            :key="station.id"
                            :value="station.id"
                            class="text-kizai-charcoal"
                        >
                            {{ station.name }}
                        </option>
                    </NativeSelect>
                </label>
                <Link
                    v-if="auth.can.createStation && stationCreateUrl"
                    :href="stationCreateUrl"
                    class="text-sidebar-foreground/65 hover:text-sidebar-foreground mx-2 mt-1 text-xs group-data-[collapsible=icon]:hidden"
                    data-test="station-create-link"
                    >+ Nouvel espace de station</Link
                >
            </SidebarHeader>

            <SidebarContent
                class="gap-2 [@media(max-height:700px)]:flex-none [@media(max-height:700px)]:overflow-visible"
            >
                <NavMain :items="workspaceItems" label="Espace de travail" />
                <NavMain :items="administrationItems" label="Administration" />
                <NavMain :items="settingsItems" label="Préférences" />
            </SidebarContent>

            <SidebarFooter
                class="gap-4 px-3 pb-4 group-data-[collapsible=icon]:px-2"
            >
                <NavFooter :items="footerNavItems" />
                <NavUser />
            </SidebarFooter>
        </div>
    </Sidebar>
</template>
