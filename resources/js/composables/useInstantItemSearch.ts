import { watchDebounced } from '@vueuse/core';
import type { WatchSource } from 'vue';

const itemSearchDebounceMilliseconds = 250;

export function useInstantItemSearch(
    search: WatchSource<string>,
    searchItems: () => void,
): void {
    watchDebounced(search, searchItems, {
        debounce: itemSearchDebounceMilliseconds,
    });
}
