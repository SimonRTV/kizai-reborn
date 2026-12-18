<script setup lang="ts">
import { computed } from 'vue';

/** `label` overrides the default label of the status (the colour still follows the status). */
const props = defineProps<{
    status?: string;
    value?: string;
    label?: string;
}>();
const status = computed(() => props.status ?? props.value ?? 'unknown');

const labels: Record<string, string> = {
    active: 'Actif',
    approved: 'Approuvée',
    available: 'Disponible',
    cancelled: 'Annulée',
    checked_out: 'Sorti',
    checkout: 'Sortie',
    completed: 'Terminée',
    confirmed: 'Confirmée',
    damage: 'Dommage',
    damaged_usable: 'Endommagé mais utilisable',
    draft: 'Brouillon',
    good: 'Bon',
    issued: 'Remis',
    in_progress: 'En cours',
    maintenance: 'Maintenance',
    manager: 'Responsable',
    member: 'Membre',
    missing: 'Manquant',
    not_issued: 'Non remis',
    offsite: 'Hors site',
    open: 'Ouvert',
    other: 'Autre',
    owner: 'Propriétaire',
    technician: 'Technicien',
    pending_inspection: 'Inspection en attente',
    pending: 'À vérifier',
    planned: 'Planifiée',
    preventive: 'Entretien préventif',
    present: 'Présent',
    moved: 'Hors emplacement',
    rejected: 'Refusée',
    requested: 'Demandée',
    reserved: 'Réservé',
    resolved: 'Résolu',
    retired: 'Retiré du service',
    return_pending: 'Retour en attente',
    return_reported: 'Retour signalé',
    return_accepted: 'Retour accepté',
    returned: 'Retourné',
    self_service: 'Libre-service',
    storage: 'Stockage',
    studio: 'Studio',
    unknown: 'Inconnu',
    unusable: 'Inutilisable',
    vehicle: 'Véhicule',
    worn: 'Usé mais utilisable',
    wrapped: 'Terminée',
    'equipment.checked_out': 'Sortie du matériel',
    'equipment.created': 'Création du matériel',
    'equipment.retired': 'Retrait du matériel',
    'equipment.return_accepted': 'Retour accepté',
    'equipment.return_reported': 'Retour signalé',
    'equipment.returned_to_service': 'Remise en service',
    'equipment.updated': 'Modification du matériel',
    'issue.opened': 'Incident ouvert',
    'issue.resolved': 'Incident résolu',
    'issue.updated': 'Suivi d’incident modifié',
    'kit.created': 'Kit créé',
    'kit.membership_changed': 'Composition du kit modifiée',
    'kit.updated': 'Kit modifié',
    'ledger.correction': 'Correction',
    'reservation.approved': 'Réservation approuvée',
    'reservation.cancelled': 'Réservation annulée',
    'reservation.conflict_overridden': 'Dérogation au conflit',
    'reservation.created': 'Réservation créée',
    'reservation.extended': 'Réservation prolongée',
    'reservation.rejected': 'Réservation refusée',
    'reservation.updated': 'Réservation modifiée',
    'reservation.preparation_updated': 'Préparation modifiée',
    'vehicle.created': 'Véhicule créé',
    'vehicle.updated': 'Véhicule modifié',
    'inventory_audit.started': 'Inventaire démarré',
    'inventory_audit.scan_recorded': 'Scan d’inventaire',
    'inventory_audit.completed': 'Inventaire terminé',
    'inventory_audit.cancelled': 'Inventaire annulé',
};

const label = computed(
    () => props.label ?? labels[status.value] ?? status.value,
);

const classes = computed(() => {
    if (
        [
            'available',
            'active',
            'good',
            'completed',
            'returned',
            'resolved',
            'present',
            'wrapped',
            'equipment.returned_to_service',
        ].includes(status.value)
    ) {
        return 'bg-kizai-soft-jade/30 text-kizai-deep-jade dark:bg-kizai-soft-jade/15 dark:text-kizai-soft-jade';
    }

    if (
        [
            'requested',
            'approved',
            'reserved',
            'worn',
            'return_pending',
            'pending_inspection',
            'pending',
            'in_progress',
            'planned',
            'preventive',
        ].includes(status.value)
    ) {
        return 'bg-kizai-pale-mustard/45 text-kizai-charcoal dark:bg-kizai-mustard/20 dark:text-kizai-pale-mustard';
    }

    if (
        [
            'checked_out',
            'issued',
            'confirmed',
            'reservation.extended',
            'vehicle.created',
            'vehicle.updated',
        ].includes(status.value)
    ) {
        return 'bg-kizai-jade/15 text-kizai-jade dark:bg-kizai-jade/30 dark:text-kizai-soft-jade';
    }

    return 'bg-kizai-terracotta/15 text-kizai-terracotta';
});
</script>

<template>
    <span
        class="inline-flex items-center rounded-full px-2.5 py-1 text-xs font-semibold whitespace-nowrap"
        :class="classes"
    >
        {{ label }}
    </span>
</template>
