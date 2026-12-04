import { usePage } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, ref } from 'vue';

/**
 * Builds the device storage key of an offline scan queue. Keys are scoped by
 * user so a shared device never replays another user's scans.
 */
export function offlineScanStorageKey(
    userId: number | string,
    scope: string,
): string {
    return `kizai.offline-scans.${userId}.${scope}`;
}

/**
 * Whether a rejected scan never reached the server: the request failed without an
 * HTTP response (dead Wi-Fi, no mobile coverage) although the browser may still
 * report `navigator.onLine`. Errors that carry a response were answered by the
 * server (validation, authorization) and are never treated as offline.
 */
export function isScanNetworkFailure(error: unknown): boolean {
    if (typeof error !== 'object' || error === null) {
        return false;
    }

    const failure = error as { name?: unknown; response?: unknown };

    return !failure.response && failure.name === 'HttpNetworkError';
}

/**
 * Queues scanned codes on the device while offline and replays them in order
 * once the connection returns.
 *
 * A scan whose request fails without an HTTP response is staged like an offline
 * scan. Staged scans replay when the browser comes back online, after the next
 * scan that reaches the server, or on demand through `syncNow`.
 *
 * @param scope Queue scope, for example `packing:{reservationId}` or `audit:{auditId}`.
 * @param submitCode Sends one code to the server; rejects when the scan fails.
 * @param userId Owner of the queue; defaults to the authenticated user.
 */
export function useOfflineScanQueue(
    scope: string,
    submitCode: (code: string) => Promise<void>,
    userId?: number | string,
) {
    const storageKey = offlineScanStorageKey(
        userId ?? usePage().props.auth.user.id,
        scope,
    );
    const pendingCodes = ref<string[]>([]);
    const syncing = ref(false);
    const syncError = ref<string | null>(null);

    function persist() {
        try {
            localStorage.setItem(
                storageKey,
                JSON.stringify(pendingCodes.value),
            );
        } catch {
            syncError.value =
                'Cet appareil ne permet pas de conserver les scans hors ligne.';
        }
    }

    function load() {
        try {
            const stored = JSON.parse(localStorage.getItem(storageKey) ?? '[]');
            pendingCodes.value = Array.isArray(stored)
                ? stored.filter(
                      (code): code is string => typeof code === 'string',
                  )
                : [];
        } catch {
            pendingCodes.value = [];
        }
    }

    function stage(code: string) {
        if (!pendingCodes.value.includes(code)) {
            pendingCodes.value.push(code);
        }

        persist();

        return 'staged' as const;
    }

    /**
     * Replays the queue first-in, first-out and stops at the first failure.
     *
     * @param force Try even when the browser reports being offline (manual retry).
     */
    async function replay(force: boolean) {
        if (syncing.value || !pendingCodes.value.length) {
            return;
        }

        if (!force && !navigator.onLine) {
            return;
        }

        syncing.value = true;
        syncError.value = null;

        while (pendingCodes.value.length && (force || navigator.onLine)) {
            try {
                await submitCode(pendingCodes.value[0]);
                pendingCodes.value.shift();
                persist();
            } catch (error) {
                syncError.value =
                    !navigator.onLine || isScanNetworkFailure(error)
                        ? 'Le réseau est toujours indisponible. Les scans restent sur cet appareil ; réessayez la synchronisation plus tard.'
                        : 'La synchronisation est interrompue. Vérifiez le premier scan en attente.';
                break;
            }
        }

        syncing.value = false;
    }

    /** Automatic replay (page load, `online` event): skipped while the browser is offline. */
    async function syncPending() {
        await replay(false);
    }

    /** Manual « Synchroniser » action: always tries, and reports when the network is still down. */
    async function syncNow() {
        await replay(true);
    }

    async function stageOrSubmit(code: string) {
        syncError.value = null;

        if (!navigator.onLine) {
            return stage(code);
        }

        try {
            await submitCode(code);
        } catch (error) {
            if (!navigator.onLine || isScanNetworkFailure(error)) {
                return stage(code);
            }

            throw error;
        }

        // The server is reachable again: drain what was staged meanwhile.
        void replay(false);

        return 'submitted' as const;
    }

    function removePending(index: number) {
        pendingCodes.value.splice(index, 1);
        persist();
    }

    onMounted(() => {
        load();
        window.addEventListener('online', syncPending);
        void syncPending();
    });
    onBeforeUnmount(() => window.removeEventListener('online', syncPending));

    return {
        storageKey,
        pendingCodes,
        syncing,
        syncError,
        stageOrSubmit,
        syncPending,
        syncNow,
        removePending,
    };
}
