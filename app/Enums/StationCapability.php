<?php

namespace App\Enums;

/**
 * What a station membership role may do inside its station.
 *
 * Managers always hold every capability. Each station decides which ones its technicians and members
 * receive (see Station::allows); unless a station says otherwise, the defaults below apply.
 */
enum StationCapability: string
{
    case OperateDesk = 'operate_desk';
    case ManageReservations = 'manage_reservations';
    case ManageCatalog = 'manage_catalog';
    case ViewFinancials = 'view_financials';
    case ManageVehicles = 'manage_vehicles';
    case ManageProductions = 'manage_productions';
    case ViewLedger = 'view_ledger';
    case ManageMaintenance = 'manage_maintenance';
    case RunInventoryAudits = 'run_inventory_audits';
    case PrintLabels = 'print_labels';

    /**
     * French label shown in the role settings.
     */
    public function label(): string
    {
        return match ($this) {
            self::OperateDesk => 'Tenir le guichet matériel',
            self::ManageReservations => 'Gérer les réservations',
            self::ManageCatalog => 'Gérer le catalogue',
            self::ViewFinancials => 'Voir les données financières',
            self::ManageVehicles => 'Gérer les véhicules',
            self::ManageProductions => 'Gérer toutes les productions',
            self::ViewLedger => 'Consulter le registre',
            self::ManageMaintenance => 'Gérer les incidents et la maintenance',
            self::RunInventoryAudits => 'Réaliser les inventaires physiques',
            self::PrintLabels => 'Imprimer les étiquettes QR',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::OperateDesk => 'Voir toutes les réservations et le planning détaillé, préparer et remettre le matériel, enregistrer et accepter les retours. Inclut la sortie et le retour en libre-service.',
            self::ManageReservations => 'Approuver ou refuser les demandes, modifier et annuler toutes les réservations, réserver pour un autre membre et passer outre un conflit. Ses propres demandes sont approuvées automatiquement.',
            self::ManageCatalog => 'Créer, modifier et retirer le matériel, gérer les kits et leurs photos.',
            self::ViewFinancials => 'Voir la valeur d’achat, la garantie et le fournisseur du matériel.',
            self::ManageVehicles => 'Créer, modifier et archiver les véhicules et leur dotation fixe.',
            self::ManageProductions => 'Modifier et archiver toutes les productions de la station, pas seulement celles que l’on a créées ou que l’on dirige.',
            self::ViewLedger => 'Consulter et exporter le registre de la station, et y ajouter des corrections.',
            self::ManageMaintenance => 'Voir tous les incidents, démarrer une maintenance, remettre le matériel en service, tenir son état à jour et gérer les plans de maintenance préventive.',
            self::RunInventoryAudits => 'Démarrer, scanner, clôturer et annuler les inventaires physiques.',
            self::PrintLabels => 'Imprimer les étiquettes QR du matériel et des kits.',
        };
    }

    /**
     * Roles holding the capability in a station that has not customised it.
     *
     * @return list<MembershipRole>
     */
    public function defaultRoles(): array
    {
        return match ($this) {
            self::OperateDesk,
            self::ManageMaintenance,
            self::RunInventoryAudits,
            self::PrintLabels => [MembershipRole::Manager, MembershipRole::Technician],
            default => [MembershipRole::Manager],
        };
    }

    /**
     * Capabilities a role must also hold for this one to make sense.
     *
     * @return list<self>
     */
    public function requires(): array
    {
        return match ($this) {
            self::ManageReservations => [self::OperateDesk],
            default => [],
        };
    }
}
