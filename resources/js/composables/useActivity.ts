import { router, usePage } from '@inertiajs/vue3';
import { defaultDocument, useEventListener } from '@vueuse/core';
import {
    computed,
    onBeforeUnmount,
    onMounted,
    readonly,
    shallowRef,
    watch,
} from 'vue';
import { api } from '@/lib/api';
import { nextDelay, START_DELAY } from '@/lib/activityDelay';
import { framed, heard } from '@/lib/framed';
import { activity as activityRoute } from '@/routes';

export type ActivityTask = {
    key: string;
    label: string;
    percent: number | null;
};
export type Activity = {
    paused: boolean;
    tasks: ActivityTask[];
    version: string;
};

/** What a page wants reloaded when something it shows has changed; everything when `only` is left out. */
type PageReload = { only?: string[]; hold?: () => boolean };

/** Coming back to the tab after this long is worth one look at what happened meanwhile. */
const AWAY_MS = 60_000;

const live = shallowRef<Activity | null>(null);
let pageReload: PageReload | null = null;
let reloadWaiting = false;

/** Loads this page's data again; waits while the page is in the middle of something. */
export const reloadPage = (also: string[] = []) => {
    if (pageReload?.hold?.()) {
        reloadWaiting = true; // e.g. a card is being dragged; done when it is dropped
        return;
    }
    reloadWaiting = false;
    const only = pageReload ? pageReload.only : [];
    router.reload(
        only ? { only: [...only, 'repliesNeedingYou', ...also] } : {},
    );
};

export const useActivity = () => ({
    activity: readonly(live),
    paused: computed(() => live.value?.paused ?? false),
    /** The board, job check or CV reading with this key, while it runs. */
    task: (key: string) => live.value?.tasks.find((t) => t.key === key),
});

/** Keeps this page's data fresh: called by a page that shows something the background work changes. */
export function useActivityReload(options: PageReload = {}) {
    onMounted(() => (pageReload = options));
    onBeforeUnmount(() => {
        if (pageReload !== options) return;
        pageReload = null;
        reloadWaiting = false;
    });
    if (options.hold)
        watch(options.hold, (held) => {
            if (!held && reloadWaiting) reloadPage();
        });
}

/**
 * The app's only timer. Asks one small question while something runs in the background, less and less often while
 * nothing changes, and never when all is quiet or the tab is hidden. Runs once, in the layout.
 */
export function useActivityPolling() {
    const page = usePage();
    let timer: ReturnType<typeof setTimeout> | undefined;
    let delay = START_DELAY;
    let askedAt = Date.now();
    let latest = 0;
    let shownVersion = '';

    const plan = () => {
        clearTimeout(timer);
        // No document: the page is being drawn on the server, which must not start timers.
        if (!defaultDocument || defaultDocument.hidden) return;
        if (framed || !live.value?.tasks.length) return;
        timer = setTimeout(ask, delay);
    };

    const ask = async () => {
        clearTimeout(timer);
        const mine = ++latest;
        askedAt = Date.now();
        try {
            const now = await api<Activity>(activityRoute());
            if (mine !== latest) return; // a page load brought something newer meanwhile
            delay = nextDelay(delay, live.value, now);
            live.value = now;
            if (now.version !== shownVersion) {
                shownVersion = now.version;
                reloadPage();
            }
        } catch {
            delay = nextDelay(delay, null, null);
        }
        if (mine === latest) plan();
    };

    watch(
        () => page.props.activity,
        (now) => {
            if (!now) return;
            latest++;
            live.value = now;
            shownVersion = now.version;
            askedAt = Date.now();
            delay = START_DELAY;
            plan();
        },
        { immediate: true },
    );

    // In a window of the Windows 95 desktop: the desktop asks, for all of them.
    useEventListener('message', (event: MessageEvent) => {
        const message = framed ? heard(event) : null;
        // Perhaps one of Clippy's changes was switched on or off there.
        if (message?.kind === 'reload') reloadPage(['pageChanges', 'changes']);
        if (message?.kind !== 'activity') return;
        live.value = message.activity;
        if (message.activity.version === shownVersion) return;
        shownVersion = message.activity.version;
        reloadPage();
    });
    useEventListener(defaultDocument, 'visibilitychange', () => {
        if (framed) return;
        if (!defaultDocument?.hidden && Date.now() - askedAt > AWAY_MS)
            void ask();
        else plan();
    });
    onBeforeUnmount(() => clearTimeout(timer));
}
