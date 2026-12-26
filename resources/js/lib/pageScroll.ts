// A page scrolls with the browser window, unless a theme gives it a box of its own.

const ownWindow = () => {
    const page = document.querySelector("[data-slot='sidebar-inset']");

    return page && getComputedStyle(page).overflowY === 'auto' ? page : null;
};

export const pageScrollTop = (): number =>
    ownWindow()?.scrollTop ?? window.scrollY;

export const scrollPageTo = (top: number): void =>
    (ownWindow() ?? window).scrollTo(0, top);
