import type { EquipmentCategory, Location, MembershipRole } from '@/types';

export type StationMember = {
    id: number;
    name: string;
    email: string;
    role: MembershipRole;
    can_auto_approve: boolean;
    can_self_service: boolean;
    can_manage: boolean;
};

export type StationInvitationSummary = {
    id: number;
    email: string;
    role: MembershipRole;
    can_auto_approve: boolean;
    can_self_service: boolean;
    expires_at: string;
    is_expired: boolean;
    can_resend: boolean;
};

export type StationLocation = Location & {
    items_count: number;
    kits_count: number;
};

export type StationCategory = EquipmentCategory & {
    items_count: number;
};

export type StationRoleOption = {
    value: MembershipRole;
    label: string;
    configurable: boolean;
};

export type StationCapabilityOption = {
    value: string;
    label: string;
    description: string;
    requires: string[];
    default_roles: MembershipRole[];
};

export type StationSettingsSection = {
    key: string;
    title: string;
    href: string;
};

export type LocationTypeOption = {
    value: string;
    label: string;
};

export const membershipRoleLabels: Record<MembershipRole, string> = {
    manager: 'Responsable',
    technician: 'Technicien',
    member: 'Membre',
};

export const defaultCategoryColor = '#176b5b';

/**
 * French count label: « Aucun objet », « 1 objet », « 12 objets ».
 */
export function countLabel(
    count: number,
    singular: string,
    plural: string,
): string {
    if (count === 0) {
        return `Aucun ${singular}`;
    }

    return `${count} ${count === 1 ? singular : plural}`;
}
