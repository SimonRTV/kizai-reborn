export type User = {
    id: number;
    name: string;
    email: string;
    avatar?: string | null;
    email_verified_at: string | null;
    appearance: 'light' | 'dark' | 'system';
    admin_theme: 'neutral' | 'ocean' | 'forest';
    two_factor_enabled?: boolean;
    created_at: string;
    updated_at: string;
    [key: string]: unknown;
};

export type MembershipRole = 'manager' | 'technician' | 'member';

export type Station = {
    id: number;
    name: string;
    slug: string;
    timezone: string;
    self_return_requires_inspection: boolean;
    currency?: string;
};

export type StationSummary = Pick<Station, 'id' | 'name' | 'slug'> & {
    role: MembershipRole;
};

export type StationMembership = {
    role: MembershipRole;
    can_auto_approve: boolean;
    can_self_service: boolean;
    can_manage: boolean;
    can_operate: boolean;
};

export type Auth = {
    user: User;
    stations: StationSummary[];
    activeStation: Station | null;
    membership: StationMembership | null;
    can: {
        managePages: boolean;
        viewActivity: boolean;
        manageMedia: boolean;
        manageUsers: boolean;
        manageRoles: boolean;
        manageApplicationSettings: boolean;
        administerStations: boolean;
        createStation: boolean;
        manageStation: boolean;
        viewEquipment: boolean;
        manageEquipment: boolean;
        printLabels: boolean;
        viewKits: boolean;
        manageKits: boolean;
        viewReservations: boolean;
        createReservations: boolean;
        checkout: boolean;
        viewIssues: boolean;
        viewAssignedIssues: boolean;
        viewAudits: boolean;
        viewLedger: boolean;
        viewProductions: boolean;
        manageProductions: boolean;
        viewVehicles: boolean;
        manageVehicles: boolean;
        viewPlanning: boolean;
        viewMaintenance: boolean;
        reportIssues: boolean;
    };
};

export type Passkey = {
    id: number;
    name: string;
    authenticator: string | null;
    created_at_diff: string;
    last_used_at_diff: string | null;
};

export type TwoFactorConfigContent = {
    title: string;
    description: string;
    buttonText: string;
};
