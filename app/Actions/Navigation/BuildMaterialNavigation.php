<?php

namespace App\Actions\Navigation;

use App\Enums\EquipmentIssueStatus;
use App\Enums\StationCapability;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\InventoryAudit;
use App\Models\Kit;
use App\Models\LedgerEntry;
use App\Models\Production;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Route;

/**
 * Build the station-scoped sidebar items and the `auth.can` material abilities.
 *
 * An item is listed only when its ability is granted and its route is registered, so the
 * navigation keeps working while feature packages have not registered their routes yet.
 *
 * @phpstan-type MaterialAbilities array{createStation: bool, manageStation: bool, viewEquipment: bool, manageEquipment: bool, printLabels: bool, viewKits: bool, manageKits: bool, viewReservations: bool, createReservations: bool, checkout: bool, viewIssues: bool, viewAssignedIssues: bool, viewAudits: bool, viewLedger: bool, viewProductions: bool, manageProductions: bool, viewVehicles: bool, manageVehicles: bool, viewPlanning: bool, viewMaintenance: bool, reportIssues: bool}
 * @phpstan-type MaterialNavItem array{key: string, title: string, href: string, icon: string, group: 'workspace'|'administration'}
 */
class BuildMaterialNavigation
{
    /** @var list<string> */
    public const ABILITY_KEYS = [
        'createStation',
        'manageStation',
        'viewEquipment',
        'manageEquipment',
        'printLabels',
        'viewKits',
        'manageKits',
        'viewReservations',
        'createReservations',
        'checkout',
        'viewIssues',
        'viewAssignedIssues',
        'viewAudits',
        'viewLedger',
        'viewProductions',
        'manageProductions',
        'viewVehicles',
        'manageVehicles',
        'viewPlanning',
        'viewMaintenance',
        'reportIssues',
    ];

    /**
     * @param  MaterialAbilities|null  $abilities  Precomputed abilities, to avoid evaluating the policies twice.
     * @return list<MaterialNavItem>
     */
    public function handle(?User $user, ?array $abilities = null): array
    {
        if (! $user instanceof User) {
            return [];
        }

        $abilities ??= $this->abilities($user);
        $station = $user->currentStation;
        $operatesStation = $station instanceof Station
            && $user->rememberingStationMemberships(fn (): bool => $user->canInStation($station, StationCapability::OperateDesk));

        $definitions = [
            ['key' => 'checkout', 'ability' => 'checkout', 'title' => 'Scanner / sortir', 'route' => 'checkouts.create', 'parameters' => [], 'icon' => 'qr-code'],
            $operatesStation
                ? ['key' => 'reservations', 'ability' => 'viewReservations', 'title' => 'Réservations', 'route' => 'reservations.index', 'parameters' => [], 'icon' => 'calendar-days']
                : ['key' => 'reservations', 'ability' => 'viewReservations', 'title' => 'Mes réservations', 'route' => 'reservations.index', 'parameters' => ['view' => 'list', 'scope' => 'mine'], 'icon' => 'calendar-days'],
            ['key' => 'planning', 'ability' => 'viewPlanning', 'title' => 'Planning', 'route' => 'planning.index', 'parameters' => [], 'icon' => 'chart-gantt'],
            ['key' => 'productions', 'ability' => 'viewProductions', 'title' => 'Productions', 'route' => 'productions.index', 'parameters' => [], 'icon' => 'clapperboard'],
            ['key' => 'equipment', 'ability' => 'viewEquipment', 'title' => 'Matériel', 'route' => 'equipment.index', 'parameters' => [], 'icon' => 'package-search'],
            ['key' => 'kits', 'ability' => 'viewKits', 'title' => 'Kits', 'route' => 'kits.index', 'parameters' => [], 'icon' => 'boxes'],
            ['key' => 'vehicles', 'ability' => 'viewVehicles', 'title' => 'Véhicules', 'route' => 'vehicles.index', 'parameters' => [], 'icon' => 'truck'],
            ['key' => 'inventory-audits', 'ability' => 'viewAudits', 'title' => 'Inventaires physiques', 'route' => 'inventory-audits.index', 'parameters' => [], 'icon' => 'clipboard-check'],
            ['key' => 'issues', 'ability' => 'viewIssues', 'title' => 'Incidents', 'route' => 'issues.index', 'parameters' => [], 'icon' => 'triangle-alert'],
            ['key' => 'my-issues', 'ability' => 'viewAssignedIssues', 'title' => 'Mes incidents', 'route' => 'issues.index', 'parameters' => ['assigned' => 'me'], 'icon' => 'triangle-alert'],
            ['key' => 'maintenance', 'ability' => 'viewMaintenance', 'title' => 'Maintenance', 'route' => 'maintenance.index', 'parameters' => [], 'icon' => 'wrench'],
            ['key' => 'ledger', 'ability' => 'viewLedger', 'title' => 'Registre', 'route' => 'ledger.index', 'parameters' => [], 'icon' => 'scroll-text'],
            ['key' => 'qr-labels', 'ability' => 'printLabels', 'title' => 'Étiquettes QR', 'route' => 'qr-labels.index', 'parameters' => [], 'icon' => 'tags'],
            ['key' => 'station-settings', 'ability' => 'manageStation', 'title' => 'Paramètres de la station', 'route' => 'station.edit', 'parameters' => [], 'icon' => 'settings'],
        ];

        $items = [];

        foreach ($definitions as $definition) {
            if (! $abilities[$definition['ability']] || ! Route::has($definition['route'])) {
                continue;
            }

            $items[] = [
                'key' => $definition['key'],
                'title' => $definition['title'],
                'href' => route($definition['route'], $definition['parameters'], absolute: false),
                'icon' => $definition['icon'],
                'group' => 'workspace',
            ];
        }

        return $items;
    }

    /**
     * Policy-backed material abilities shared as `auth.can.*` (all false for guests).
     *
     * @return MaterialAbilities
     */
    public function abilities(?User $user): array
    {
        if (! $user instanceof User) {
            return array_fill_keys(self::ABILITY_KEYS, false);
        }

        return $user->rememberingStationMemberships(fn (): array => $this->evaluateAbilities($user));
    }

    /**
     * @return MaterialAbilities
     */
    private function evaluateAbilities(User $user): array
    {
        $station = $user->resolveCurrentStation();
        $viewReservations = $user->can('viewAny', Reservation::class);
        $viewIssues = $user->can('viewAny', EquipmentIssue::class);

        return [
            'createStation' => $user->can('create', Station::class),
            'manageStation' => $station instanceof Station && $user->can('manageMembers', $station),
            'viewEquipment' => $user->can('viewAny', EquipmentItem::class),
            'manageEquipment' => $user->can('create', EquipmentItem::class),
            'printLabels' => $user->can('printLabels', EquipmentItem::class),
            'viewKits' => $user->can('viewAny', Kit::class),
            'manageKits' => $user->can('create', Kit::class),
            'viewReservations' => $viewReservations,
            'createReservations' => $user->can('create', Reservation::class),
            'checkout' => $station instanceof Station
                && $user->can('useQrCheckout', Reservation::class)
                && $user->can('create', Reservation::class),
            'viewIssues' => $viewIssues,
            'viewAssignedIssues' => ! $viewIssues
                && $station instanceof Station
                && $user->can('viewAssigned', EquipmentIssue::class)
                && $station->equipmentIssues()
                    ->where('status', EquipmentIssueStatus::Open)
                    ->whereHas('assignees', fn (Builder $query): Builder => $query->whereKey($user->id))
                    ->exists(),
            'viewAudits' => $user->can('viewAny', InventoryAudit::class),
            'viewLedger' => $user->can('viewAny', LedgerEntry::class),
            'viewProductions' => $user->can('viewAny', Production::class),
            'manageProductions' => $user->can('create', Production::class),
            'viewVehicles' => $user->can('viewAny', Vehicle::class),
            'manageVehicles' => $user->can('create', Vehicle::class),
            'viewPlanning' => $viewReservations,
            'viewMaintenance' => $viewIssues,
            'reportIssues' => $user->can('report', EquipmentIssue::class),
        ];
    }
}
