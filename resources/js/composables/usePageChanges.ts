import { router, usePage } from '@inertiajs/vue3';
import { useEventListener } from '@vueuse/core';
import { onBeforeUnmount, onMounted, watch } from 'vue';
import { toast } from 'vue-sonner';
import { api } from '@/lib/api';
import { framed, heard, tell, tellFrames } from '@/lib/framed';
import type { PageChange } from '@/lib/pageApp';
import { runScript } from '@/lib/pageApp';
import { board } from '@/routes';
import { update } from '@/routes/page-changes';

/** Kept while a script starts. Still there on the next load: the script never came back and froze the page. */
const STARTING = 'page-change-starting';

const styleOf = (id: number) =>
    document.querySelector(`style[data-page-change="${id}"]`);

/** What applies on this page, and the list of all changes where that is shown (Settings → Appearance). */
const reload = () => router.reload({ only: ['pageChanges', 'changes'] });

/** Loads the changes again, here and in the other windows of the Windows 95 desktop. */
export const refreshPageChanges = () => {
    reload();
    tellFrames({ kind: 'changes' });
};

export const switchPageChange = async (
    change: Pick<PageChange, 'id' | 'js'>,
    enabled: boolean,
) => {
    await api(update(change.id), { enabled });
    // A script may have left anything behind; only a new page is surely without it.
    if (!enabled && change.js) window.location.reload();
    else refreshPageChanges();
};

/** An effect to start once its script runs: none does on Settings → Appearance. */
let due: { id: number; event: string; until: number } | null = null;

/** Starts a saved effect that waits for its event. In the Windows 95 theme it plays on the desktop, not in a window. */
export const startEffect = (id: number, event: string) =>
    tell(framed ? window.parent : window, { kind: 'start', id, event });

/** Lays Clippy's saved changes over every page they are for. Called once, by the layout. */
export function usePageChanges() {
    const page = usePage();
    const running = new Map<number, () => void>();
    let frozen: number | null = null;
    let shown = '';

    const start = (change: PageChange) => {
        const key = STARTING + window.name;
        sessionStorage.setItem(key, String(change.id));
        const stop = runScript(change);
        sessionStorage.removeItem(key);

        return stop;
    };
    const stopAll = () => {
        running.forEach((stop) => stop());
        running.clear();
    };

    const apply = () => {
        // For Clippy, who may be asked in another window about this page.
        document.documentElement.dataset.page = page.component;
        const here = page.props.pageChanges.filter(
            (c) =>
                c.id !== frozen &&
                !(c.overlay && framed) &&
                (c.component === null || c.component === page.component),
        );
        const now = [
            page.component,
            page.url.split('?')[0],
            ...here.map((c) => c.id),
        ].join('|');
        if (now === shown) return; // only the page's data was loaded again
        shown = now;

        document
            .querySelectorAll<HTMLElement>('style[data-page-change]')
            .forEach((style) => {
                const id = Number(style.dataset.pageChange);
                if (!here.some((c) => c.id === id && c.css)) style.remove();
            });
        for (const { id, css } of here) {
            if (!css || styleOf(id)) continue;
            const style = document.createElement('style');
            style.dataset.pageChange = String(id);
            style.textContent = css;
            document.head.append(style);
        }

        stopAll();
        for (const change of here) {
            if (change.js) running.set(change.id, start(change));
        }
        if (due && running.has(due.id)) {
            const { event, until } = due;
            due = null;
            if (Date.now() < until) {
                setTimeout(() => window.dispatchEvent(new Event(event)), 300);
            }
        }
    };

    onMounted(() => {
        const key = STARTING + window.name;
        const id = Number(sessionStorage.getItem(key));
        sessionStorage.removeItem(key);
        const culprit = page.props.pageChanges.find((c) => c.id === id);
        if (culprit) {
            frozen = culprit.id;
            void api(update(culprit.id), { enabled: false }).catch(() => {});
            toast.error(
                `“${culprit.title}” froze this page, so it is switched off now.`,
            );
        }
        apply();
    });
    // After the new page is drawn.
    watch(
        () => [page.component, page.url, page.props.pageChanges],
        () => apply(),
        { flush: 'post' },
    );
    useEventListener('message', (event: MessageEvent) => {
        const message = heard(event);
        if (message?.kind === 'changes') reload();
        // A one-off, asked for in the chat: it runs in the window in front.
        if (message?.kind === 'run') runScript(message.change);
        if (message?.kind === 'start') {
            const { id, event: name } = message;
            if (running.has(id)) window.dispatchEvent(new Event(name));
            else {
                due = { id, event: name, until: Date.now() + 15_000 };
                router.visit(board());
            }
        }
    });
    onBeforeUnmount(stopAll);
}
