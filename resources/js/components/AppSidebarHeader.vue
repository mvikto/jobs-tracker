<script setup lang="ts">
import ActivityStatus from '@/components/ActivityStatus.vue';
import AiUseButton from '@/components/AiUseButton.vue';
import Breadcrumbs from '@/components/Breadcrumbs.vue';
import { SidebarTrigger } from '@/components/ui/sidebar';
import type { BreadcrumbItem } from '@/types';

withDefaults(
    defineProps<{
        breadcrumbs?: BreadcrumbItem[];
    }>(),
    {
        breadcrumbs: () => [],
    },
);
</script>

<template>
    <header
        class="flex h-14 shrink-0 items-center gap-3 border-b border-sidebar-border/70 px-4"
        data-slot="page-header"
    >
        <div class="flex min-w-0 items-center gap-2">
            <SidebarTrigger class="-ml-1" />
            <template v-if="breadcrumbs && breadcrumbs.length > 0">
                <Breadcrumbs :breadcrumbs="breadcrumbs" />
            </template>
        </div>
        <div
            class="ml-auto flex shrink-0 items-center gap-3 md:min-w-0 md:shrink"
        >
            <ActivityStatus class="hidden max-w-md md:flex" />
            <AiUseButton />
        </div>
    </header>
    <!-- On a phone the header has no room for it. -->
    <ActivityStatus
        class="border-b border-sidebar-border/70 px-4 py-1.5 md:hidden"
        data-slot="activity-row"
    />
</template>
