import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { type NavItem, type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import { Cable, Cpu, LayoutGrid, LineChart, PackagePlus } from 'lucide-react';
import { useMemo } from 'react';
import AppLogo from './app-logo';

export function AppSidebar() {
    const { auth } = usePage<SharedData>().props;
    const canProvision = Boolean(auth.user?.can_provision_devices);

    const mainNavItems = useMemo<NavItem[]>(() => {
        const items: NavItem[] = [
            {
                title: 'Dashboard',
                url: '/dashboard',
                icon: LayoutGrid,
            },
            {
                title: 'History',
                url: '/history',
                icon: LineChart,
            },
            {
                title: 'Channels',
                url: '/channels',
                icon: Cable,
            },
            {
                title: 'Devices',
                url: '/devices',
                icon: Cpu,
            },
        ];

        if (canProvision) {
            items.push({
                title: 'Provision',
                url: '/devices/provision',
                icon: PackagePlus,
            });
        }

        return items;
    }, [canProvision]);

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href="/dashboard" prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <NavMain items={mainNavItems} />
            </SidebarContent>

            <SidebarFooter>
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
