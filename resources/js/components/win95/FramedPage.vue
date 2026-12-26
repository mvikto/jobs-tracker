<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { defaultDocument, useEventListener } from '@vueuse/core';
import { onBeforeUnmount, watch } from 'vue';
import { useWindowDrag } from '@/composables/useWindowDrag';
import { tell } from '@/lib/framed';
import { redrawScrollbars } from '@/lib/pageScroll';
import type { BreadcrumbItem } from '@/types';

/** What a page does while it is shown in a window of the Windows 95 desktop: it keeps the desktop posted. */
const props = defineProps<{ breadcrumbs: BreadcrumbItem[] }>();
const page = usePage();
const desktop = window.parent;

watch(
    () => [page.url, props.breadcrumbs.at(-1)?.title ?? page.props.name],
    ([url, title]) => tell(desktop, { kind: 'page', url: url!, title: title! }),
    { immediate: true },
);
useEventListener(
    defaultDocument,
    'pointerdown',
    () => tell(desktop, { kind: 'front' }),
    { capture: true },
);
onBeforeUnmount(
    router.on('finish', ({ detail: { visit } }) => {
        if (visit.method !== 'get' && visit.completed) {
            tell(desktop, { kind: 'changed' });
        }
    }),
);
onBeforeUnmount(
    router.on('navigate', () => requestAnimationFrame(redrawScrollbars)),
);
// Its dialogs can be moved too.
useWindowDrag({
    desk: () => ({
        w: document.documentElement.clientWidth,
        h: window.innerHeight,
    }),
});
</script>

<template>
    <slot />
</template>
