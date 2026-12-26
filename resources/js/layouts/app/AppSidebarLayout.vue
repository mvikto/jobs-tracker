<script setup lang="ts">
import { defineAsyncComponent, onMounted, ref } from 'vue';
import AppContent from '@/components/AppContent.vue';
import AppShell from '@/components/AppShell.vue';
import AppSidebar from '@/components/AppSidebar.vue';
import AppSidebarHeader from '@/components/AppSidebarHeader.vue';
import HintLayer from '@/components/HintLayer.vue';
import TopProgress from '@/components/TopProgress.vue';
import { Toaster } from '@/components/ui/sonner';
import { useActivityPolling } from '@/composables/useActivity';
import { useAppearance } from '@/composables/useAppearance';
import { framed } from '@/lib/framed';
import type { BreadcrumbItem } from '@/types';

// Loaded only when shown, so they cost the other pages nothing.
const Desktop95 = defineAsyncComponent(
    () => import('@/components/win95/Desktop95.vue'),
);
const FramedPage = defineAsyncComponent(
    () => import('@/components/win95/FramedPage.vue'),
);

type Props = {
    breadcrumbs?: BreadcrumbItem[];
};

withDefaults(defineProps<Props>(), {
    breadcrumbs: () => [],
});

useActivityPolling();
const { appearance } = useAppearance();
// Known only in the browser, so the page starts as the server drew it.
const inFrame = ref(false);
onMounted(() => (inFrame.value = framed));
</script>

<template>
    <AppShell variant="sidebar">
        <TopProgress />
        <AppSidebar />
        <AppContent variant="sidebar" class="min-w-0 overflow-x-clip">
            <AppSidebarHeader :breadcrumbs="breadcrumbs" />
            <slot />
        </AppContent>
        <FramedPage v-if="inFrame" :breadcrumbs="breadcrumbs" />
        <template v-else>
            <Desktop95
                v-if="appearance === 'win95'"
                :breadcrumbs="breadcrumbs"
            />
        </template>
        <HintLayer />
        <Toaster position="bottom-center" />
    </AppShell>
</template>
