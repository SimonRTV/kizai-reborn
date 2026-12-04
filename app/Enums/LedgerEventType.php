<?php

namespace App\Enums;

enum LedgerEventType: string
{
    case EquipmentCreated = 'equipment.created';
    case EquipmentUpdated = 'equipment.updated';
    case EquipmentRetired = 'equipment.retired';
    case EquipmentReturnedToService = 'equipment.returned_to_service';
    case KitCreated = 'kit.created';
    case KitUpdated = 'kit.updated';
    case KitMembershipChanged = 'kit.membership_changed';
    case VehicleCreated = 'vehicle.created';
    case VehicleUpdated = 'vehicle.updated';
    case ReservationCreated = 'reservation.created';
    case ReservationUpdated = 'reservation.updated';
    case ReservationExtended = 'reservation.extended';
    case ReservationApproved = 'reservation.approved';
    case ReservationRejected = 'reservation.rejected';
    case ReservationCancelled = 'reservation.cancelled';
    case ConflictOverridden = 'reservation.conflict_overridden';
    case ReservationPreparationUpdated = 'reservation.preparation_updated';
    case EquipmentCheckedOut = 'equipment.checked_out';
    case ReturnReported = 'equipment.return_reported';
    case ReturnAccepted = 'equipment.return_accepted';
    case IssueOpened = 'issue.opened';
    case IssueResolved = 'issue.resolved';
    case IssueUpdated = 'issue.updated';
    case InventoryAuditStarted = 'inventory_audit.started';
    case InventoryAuditScanRecorded = 'inventory_audit.scan_recorded';
    case InventoryAuditCompleted = 'inventory_audit.completed';
    case InventoryAuditCancelled = 'inventory_audit.cancelled';
    case Correction = 'ledger.correction';

    /**
     * French badge label shown on each ledger entry.
     */
    public function label(): string
    {
        return match ($this) {
            self::EquipmentCreated => 'Création du matériel',
            self::EquipmentUpdated => 'Modification du matériel',
            self::EquipmentRetired => 'Retrait du matériel',
            self::EquipmentReturnedToService => 'Remise en service',
            self::KitCreated => 'Kit créé',
            self::KitUpdated => 'Kit modifié',
            self::KitMembershipChanged => 'Composition du kit modifiée',
            self::VehicleCreated => 'Véhicule créé',
            self::VehicleUpdated => 'Véhicule modifié',
            self::ReservationCreated => 'Réservation créée',
            self::ReservationUpdated => 'Réservation modifiée',
            self::ReservationExtended => 'Réservation prolongée',
            self::ReservationApproved => 'Réservation approuvée',
            self::ReservationRejected => 'Réservation refusée',
            self::ReservationCancelled => 'Réservation annulée',
            self::ConflictOverridden => 'Dérogation au conflit',
            self::ReservationPreparationUpdated => 'Préparation modifiée',
            self::EquipmentCheckedOut => 'Sortie du matériel',
            self::ReturnReported => 'Retour signalé',
            self::ReturnAccepted => 'Retour accepté',
            self::IssueOpened => 'Incident ouvert',
            self::IssueResolved => 'Incident résolu',
            self::IssueUpdated => 'Suivi d’incident modifié',
            self::InventoryAuditStarted => 'Inventaire démarré',
            self::InventoryAuditScanRecorded => 'Scan d’inventaire',
            self::InventoryAuditCompleted => 'Inventaire terminé',
            self::InventoryAuditCancelled => 'Inventaire annulé',
            self::Correction => 'Correction',
        };
    }

    /**
     * French label used by the ledger event type filter.
     */
    public function filterLabel(): string
    {
        return match ($this) {
            self::EquipmentCreated => 'Création du matériel',
            self::EquipmentUpdated => 'Modification du matériel',
            self::EquipmentRetired => 'Retrait du matériel',
            self::EquipmentReturnedToService => 'Remise en service du matériel',
            self::KitCreated => 'Création d’un kit',
            self::KitUpdated => 'Modification d’un kit',
            self::KitMembershipChanged => 'Modification de la composition du kit',
            self::VehicleCreated => 'Création d’un véhicule',
            self::VehicleUpdated => 'Modification d’un véhicule',
            self::ReservationCreated => 'Création d’une réservation',
            self::ReservationUpdated => 'Modification d’une réservation',
            self::ReservationExtended => 'Prolongation d’une réservation',
            self::ReservationApproved => 'Approbation d’une réservation',
            self::ReservationRejected => 'Refus d’une réservation',
            self::ReservationCancelled => 'Annulation d’une réservation',
            self::ConflictOverridden => 'Dérogation à un conflit',
            self::ReservationPreparationUpdated => 'Préparation de remise',
            self::EquipmentCheckedOut => 'Sortie du matériel',
            self::ReturnReported => 'Retour signalé',
            self::ReturnAccepted => 'Retour accepté',
            self::IssueOpened => 'Ouverture d’un incident',
            self::IssueResolved => 'Résolution d’un incident',
            self::IssueUpdated => 'Modification du suivi d’un incident',
            self::InventoryAuditStarted => 'Démarrage d’un inventaire',
            self::InventoryAuditScanRecorded => 'Scan d’inventaire',
            self::InventoryAuditCompleted => 'Rapprochement d’un inventaire',
            self::InventoryAuditCancelled => 'Annulation d’un inventaire',
            self::Correction => 'Correction du registre',
        };
    }
}
