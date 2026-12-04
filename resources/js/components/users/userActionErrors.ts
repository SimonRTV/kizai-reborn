import { toast } from 'vue-sonner';

/**
 * Show why an account action (suspend, delete, …) was refused.
 *
 * The user actions report their safeguards (last administrator, only active owner of a station, open
 * reservations) under the `user` key, which no form field displays: surface it as an error toast.
 */
export function showUserActionError(errors: Record<string, string>): void {
    toast.error(
        errors.user ??
            Object.values(errors)[0] ??
            'L’action n’a pas pu être effectuée.',
    );
}
