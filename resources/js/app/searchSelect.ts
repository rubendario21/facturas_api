import type { Directive } from 'vue';

interface Enhanced extends HTMLSelectElement { searchSelect?: { refresh(): void; destroy(): void } }
declare global {
    interface Window { SearchSelect?: { enhance(select: HTMLSelectElement): void } }
}

/** v-search: lista con buscador sobre un <select> (public/assets/search-select.js, compartido con el portal). */
export const vSearch: Directive<Enhanced> = {
    mounted: (el) => window.SearchSelect?.enhance(el),
    updated: (el) => el.searchSelect?.refresh(),
    beforeUnmount: (el) => el.searchSelect?.destroy(),
};
