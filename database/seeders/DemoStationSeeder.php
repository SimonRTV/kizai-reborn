<?php

namespace Database\Seeders;

use App\Actions\Equipment\RetireEquipmentItem;
use App\Actions\Equipment\SaveEquipmentItem;
use App\Actions\Issues\UpdateEquipmentIssueDetails;
use App\Actions\Kits\SaveKit;
use App\Actions\Ledger\RecordLedgerEntry;
use App\Actions\Maintenance\SaveMaintenancePlan;
use App\Actions\Productions\SaveProduction;
use App\Actions\Stations\AssignStationTeamRole;
use App\Actions\Vehicles\ArchiveVehicle;
use App\Actions\Vehicles\SaveVehicle;
use App\Actions\Vehicles\VehicleOdometer;
use App\Enums\ConditionReportPhase;
use App\Enums\EquipmentCondition;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentIssueType;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\HandoffMode;
use App\Enums\LedgerEventType;
use App\Enums\LocationType;
use App\Enums\ProductionStatus;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Models\ConditionReport;
use App\Models\EquipmentCategory;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Location;
use App\Models\MaintenancePlan;
use App\Models\Production;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Seed the "Télévision Démo Kizai" station (CHF): 9 members, 4 invitations, 9 locations, 12 categories and
 * 145 items with their purchase values. The pool has 116 items in 12 kits. Two production vans (OB van
 * "Car régie 1" and reportage van "Véhicule ENG 2") carry 26 fitted items in their indivisible loadouts, and
 * a third van is archived. There are 7 productions with their crews and 65 reservations across every status,
 * 40 of them linked to a production and 5 travelling in a van, with odometer readings. Also seeded: 9
 * maintenance plans (4 due and 1 overdue), repairs with work-order details, missing and retired equipment,
 * evidence photos and the matching immutable ledger.
 *
 * Running it again never duplicates anything. A station seeded before the productions, vans and
 * maintenance plans existed keeps its history: it is tidied up (studio location type, coherent requesters,
 * no retired or missing member in a kit, no pool equipment parked in a van) and receives the missing
 * catalogue values, vans, productions and maintenance plans.
 */
class DemoStationSeeder extends Seeder
{
    public const STATION_SLUG = 'kizai-demo-television';

    public const EVIDENCE_TAG = 'preuve';

    public const REPORT_NOTES = [
        'completed_checkout' => 'Vérifié selon la fiche de sortie ; commandes, ports et accessoires présents.',
        'completed_return' => 'Retourné complet, testé et replacé dans la zone de stockage attribuée.',
        'managed_checkout' => 'Remis à l’équipe responsable après un contrôle d’état conjoint.',
        'partial_return' => 'Un élément a été retourné plus tôt ; le reste demeure auprès de l’équipe.',
        'self_checkout' => 'Sortie en libre-service effectuée depuis le local du matériel.',
        'pending_return' => 'L’équipe a signalé le retour ; l’inspection par un responsable et la vérification du rangement restent requises.',
    ];

    /** Every seeded reservation purpose starts with this text (the image seeder relies on it). */
    public const PURPOSE_PREFIX = 'Ensemble de production audiovisuelle pour ';

    /** Plate of the OB van "Car régie 1". */
    public const OB_VAN_PLATE = 'ZH 451200';

    /** Plate of the reportage van "Véhicule ENG 2". */
    public const ENG_VAN_PLATE = 'ZH 527318';

    /** Category of the control-room equipment fitted in the OB van. */
    public const CONTROL_ROOM_CATEGORY = 'Régie et diffusion';

    /**
     * @var list<array{name: string, email: string, role: 'manager'|'technician'|'member', auto: bool, self: bool}>
     */
    private const MEMBERS = [
        ['name' => 'Utilisateur test', 'email' => 'test@example.com', 'role' => 'manager', 'auto' => true, 'self' => true],
        ['name' => 'Sophie Keller', 'email' => 'sophie.keller@example.com', 'role' => 'manager', 'auto' => true, 'self' => true],
        ['name' => 'Marco Rossi', 'email' => 'marco.rossi@example.com', 'role' => 'manager', 'auto' => true, 'self' => true],
        ['name' => 'Nadia Benali', 'email' => 'nadia.benali@example.com', 'role' => 'member', 'auto' => true, 'self' => true],
        ['name' => 'Pierre Dubois', 'email' => 'pierre.dubois@example.com', 'role' => 'member', 'auto' => false, 'self' => true],
        ['name' => 'Lea Meier', 'email' => 'lea.meier@example.com', 'role' => 'member', 'auto' => false, 'self' => false],
        ['name' => 'Jonas Frei', 'email' => 'jonas.frei@example.com', 'role' => 'technician', 'auto' => true, 'self' => true],
        ['name' => 'Maya Fernandes', 'email' => 'maya.fernandes@example.com', 'role' => 'member', 'auto' => false, 'self' => true],
        ['name' => 'David Nguyen', 'email' => 'david.nguyen@example.com', 'role' => 'member', 'auto' => false, 'self' => false],
    ];

    /** Where each category of the pool is stored between two bookings. */
    private const CATEGORY_HOMES = [
        'Caméras' => 'Réserve des caméras',
        'Objectifs' => 'Réserve des caméras',
        'Audio' => 'Réserve audio',
        'Éclairage' => 'Zone éclairage',
        'Machinerie' => 'Zone éclairage',
    ];

    private const DEFAULT_HOME = 'Local principal du matériel';

    /** Reservation statuses during which the equipment is taken (history included). */
    private const BOOKED_STATUSES = [
        ReservationStatus::Requested,
        ReservationStatus::Approved,
        ReservationStatus::CheckedOut,
        ReservationStatus::ReturnPending,
        ReservationStatus::Completed,
    ];

    /** Reservation statuses that still expect their equipment. */
    private const OPEN_STATUSES = [
        ReservationStatus::Draft,
        ReservationStatus::Requested,
        ReservationStatus::Approved,
        ReservationStatus::CheckedOut,
        ReservationStatus::ReturnPending,
    ];

    /** Descriptions of the repairs the seeder opens (used to find them again on an existing station). */
    private const REPAIR_DESCRIPTIONS = [
        'damage' => 'Dommage dû à un choc constaté sur le boîtier ; le fonctionnement reste possible dans l’attente d’une évaluation.',
        'maintenance' => 'L’appareil a échoué à son autotest de démarrage et reste chez le partenaire technique.',
    ];

    /** Notes of the vehicle locations, without any plate (the plate lives on the vehicle). */
    private const VEHICLE_LOCATION_NOTES = [
        'Car régie 1' => ['legacy' => 'Véhicule de retransmission extérieure ZH 451200.', 'notes' => 'Espace de chargement du car de retransmission extérieure.'],
        'Véhicule ENG 2' => ['legacy' => 'Véhicule de reportage quotidien.', 'notes' => 'Espace de chargement du véhicule de reportage quotidien.'],
    ];

    /** Title prefixes of the seeded reservations, by the production they belong to. */
    private const PRODUCTION_TITLES = [
        'news' => ['Reportage pour le journal du soir', 'Permanence pour l’actualité urgente', 'Couverture d’une conférence de presse', 'Production d’un sujet météo'],
        'magazine' => ['Enregistrement d’une interview en studio', 'Sujet culturel en direct', 'Interview pour un portrait d’entreprise'],
        'documentary' => ['Tournage documentaire en extérieur'],
        'election' => ['Contribution au plateau électoral'],
    ];

    /**
     * Purchase price (CHF) and supplier per model, for the catalogue values.
     *
     * @var array<string, array{0: int, 1: string}>
     */
    private const CATALOG_VALUES = [
        'FX6' => [6900, 'Broadcast Systems Zurich SA'],
        'PXW-Z280' => [9800, 'Broadcast Systems Zurich SA'],
        'C300 Mark III' => [11500, 'Broadcast Systems Zurich SA'],
        'A7S III' => [3900, 'Broadcast Systems Zurich SA'],
        'CN7x17 KAS S' => [18500, 'Broadcast Systems Zurich SA'],
        'FE 24-70mm F2.8 GM II' => [2300, 'Broadcast Systems Zurich SA'],
        'CN-E 18-80mm' => [6200, 'Broadcast Systems Zurich SA'],
        '14-24mm F2.8 DG DN' => [1450, 'Broadcast Systems Zurich SA'],
        'EW-DP ME2' => [1050, 'Audio Pro Suisse SA'],
        'MKH 416' => [990, 'Audio Pro Suisse SA'],
        'MixPre-6 II' => [1050, 'Audio Pro Suisse SA'],
        'NTG5' => [520, 'Audio Pro Suisse SA'],
        'LS 600d Pro' => [1900, 'Lumière Service Lausanne SA'],
        'SkyPanel S60-C' => [7200, 'Lumière Service Lausanne SA'],
        'Nova P300c' => [1950, 'Lumière Service Lausanne SA'],
        'Titan Tube' => [850, 'Lumière Service Lausanne SA'],
        '1004BAC' => [190, 'Lumière Service Lausanne SA'],
        'A2030D' => [260, 'Lumière Service Lausanne SA'],
        'Flowtech 75' => [2900, 'Lumière Service Lausanne SA'],
        'Cine 7' => [2400, 'Data & Media Distribution AG'],
        'Ninja Ultra' => [790, 'Data & Media Distribution AG'],
        'LMD-A170' => [2900, 'Broadcast Systems Zurich SA'],
        'Helix Max 150' => [520, 'Data & Media Distribution AG'],
        'V150MICRO' => [480, 'Data & Media Distribution AG'],
        'VL-M150D' => [690, 'Data & Media Distribution AG'],
        'Solidcom C1 Pro' => [1700, 'Data & Media Distribution AG'],
        'Bolt 6 LT' => [3400, 'Data & Media Distribution AG'],
        'R7' => [520, 'Data & Media Distribution AG'],
        'CEA-G160T' => [520, 'Data & Media Distribution AG'],
        'PRO-G40 4TB' => [650, 'Data & Media Distribution AG'],
        'AV PRO CFexpress 1TB' => [480, 'Data & Media Distribution AG'],
        'Nucleus-M' => [1300, 'Data & Media Distribution AG'],
        'Sync E mkII' => [290, 'Data & Media Distribution AG'],
        'QS Mini' => [340, 'Audio Pro Suisse SA'],
        'ATEM 4 M/E Constellation 4K' => [10900, 'Broadcast Systems Zurich SA'],
        'HDC-3500' => [42000, 'Broadcast Systems Zurich SA'],
        'HDCU-3500' => [21500, 'Broadcast Systems Zurich SA'],
        'Bolero S' => [18500, 'Intercom Solutions Suisse AG'],
        'HyperDeck Extreme 8K HDR' => [5200, 'Broadcast Systems Zurich SA'],
        'MultiView 16' => [1450, 'Broadcast Systems Zurich SA'],
        'DM7 Compact' => [13900, 'Audio Pro Suisse SA'],
        'LV5600' => [16800, 'Broadcast Systems Zurich SA'],
        'Smart-UPS SRT 5000' => [4300, 'Data & Media Distribution AG'],
        'CEE 32A / 6×T13' => [1150, 'Data & Media Distribution AG'],
        'SMPTE 311M 300 m' => [4900, 'Data & Media Distribution AG'],
        'LU800' => [19800, 'Broadcast Systems Zurich SA'],
        'Phoenix Inverter 12/1200' => [790, 'Data & Media Distribution AG'],
        'Sprinter 519 CDI' => [268000, 'Carrosserie broadcast partenaire, Winterthour'],
        'Crafter 35 TDI 4MOTION' => [74500, 'Garage utilitaires partenaire, Schlieren'],
        'Daily 35S16' => [61000, 'Garage utilitaires partenaire, Schlieren'],
    ];

    private AssignStationTeamRole $assignStationTeamRole;

    private RecordLedgerEntry $ledger;

    private Station $station;

    private User $owner;

    private bool $withProductionLayer = true;

    /** @var Collection<int, User> */
    private Collection $users;

    /** @var Collection<string, EquipmentCategory> */
    private Collection $categories;

    /** @var Collection<string, Location> */
    private Collection $locations;

    /** @var Collection<int, EquipmentItem> */
    private Collection $equipment;

    /** @var Collection<int, Kit> */
    private Collection $kits;

    /** @var Collection<int, EquipmentItem> */
    private Collection $retirementCandidates;

    /**
     * Seed only the historical pool (no catalogue values, vans, productions or maintenance plans), as the
     * demo seeder did before those features existed. Used to test the backfill of such a station.
     */
    public function withoutProductionLayer(): static
    {
        $this->withProductionLayer = false;

        return $this;
    }

    public function run(RecordLedgerEntry $ledger, ?AssignStationTeamRole $assignStationTeamRole = null): void
    {
        $this->ledger = $ledger;
        $this->assignStationTeamRole = $assignStationTeamRole ?? app(AssignStationTeamRole::class);

        DB::transaction(function (): void {
            $this->owner = $this->verifiedUser('Utilisateur test', 'test@example.com');
            $this->station = Station::query()->firstOrCreate(
                ['slug' => self::STATION_SLUG],
                [
                    'name' => 'Télévision Démo Kizai',
                    'timezone' => 'Europe/Zurich',
                    'currency' => 'CHF',
                    'self_return_requires_inspection' => true,
                ],
            );

            if ($this->station->equipmentItems()->exists()) {
                $this->activateForOwner();
                $this->assignTeamRoleToMembers();

                if ($this->withProductionLayer) {
                    $this->loadExistingWorkspace();
                    $this->tidyExistingWorkspace();
                    $this->seedProductionLayer();
                }

                return;
            }

            $this->seedUsers();
            $this->seedInvitations();
            $this->seedLocations();
            $this->seedCategories();
            $this->seedEquipment();
            $this->seedKits();
            $this->seedReservations();
            $this->seedEquipmentIssues();
            $this->seedRetiredEquipment();
            $this->activateForOwner();
            $this->assignTeamRoleToMembers();

            if ($this->withProductionLayer) {
                $this->seedProductionLayer();
            }
        });

        app(DemoImageSeeder::class)->run();
    }

    /**
     * Give every demo member the baseline station team role so they can open the material pages.
     */
    private function assignTeamRoleToMembers(): void
    {
        $this->station->users()->get()->each(fn (User $user) => $this->assignStationTeamRole->handle($user));
    }

    private function seedUsers(): void
    {
        $this->users = collect(self::MEMBERS)->map(function (array $member): User {
            $user = $member['email'] === $this->owner->email
                ? $this->owner
                : $this->verifiedUser($member['name'], $member['email']);

            $this->station->users()->syncWithoutDetaching([$user->id => [
                'role' => $member['role'],
                'can_auto_approve' => $member['auto'],
                'can_self_service' => $member['self'],
            ]]);

            return $user;
        })->values();
    }

    private function seedInvitations(): void
    {
        $invitations = [
            ['email' => 'freelancer.camera@example.com', 'role' => 'member', 'auto' => false, 'self' => true, 'expires' => now()->addDays(7)],
            ['email' => 'sound.operator@example.com', 'role' => 'member', 'auto' => false, 'self' => false, 'expires' => now()->addDays(5)],
            ['email' => 'expired.freelancer@example.com', 'role' => 'member', 'auto' => false, 'self' => false, 'expires' => now()->subDays(2)],
            ['email' => 'visiting.producer@example.com', 'role' => 'manager', 'auto' => true, 'self' => true, 'expires' => now()->addDays(3)],
        ];

        foreach ($invitations as $invitation) {
            $this->station->invitations()->create([
                'email' => $invitation['email'],
                'role' => $invitation['role'],
                'can_auto_approve' => $invitation['auto'],
                'can_self_service' => $invitation['self'],
                'invited_by_id' => $this->owner->id,
                'expires_at' => $invitation['expires'],
            ]);
        }
    }

    private function seedLocations(): void
    {
        $locations = [
            ['name' => 'Local principal du matériel', 'type' => LocationType::Storage, 'address' => 'Bâtiment des studios, niveau -1', 'notes' => 'Comptoir principal de remise et stockage général.'],
            ['name' => 'Réserve des caméras', 'type' => LocationType::Storage, 'address' => 'Bâtiment des studios, local B12', 'notes' => 'Climatisation contrôlée et accès journalisés.'],
            ['name' => 'Réserve audio', 'type' => LocationType::Storage, 'address' => 'Bâtiment des studios, local B14', 'notes' => 'Le tableau de coordination RF se trouve près de l’entrée.'],
            ['name' => 'Zone éclairage', 'type' => LocationType::Storage, 'address' => 'Quai de chargement, zone 3', 'notes' => 'Recharger les batteries avant de ranger les projecteurs.'],
            ['name' => 'Plateau du studio A', 'type' => LocationType::Studio, 'address' => 'Studio A', 'notes' => 'Zone temporaire de préparation des productions.'],
            ['name' => 'Car régie 1', 'type' => LocationType::Vehicle, 'address' => 'Dépôt des véhicules', 'notes' => self::VEHICLE_LOCATION_NOTES['Car régie 1']['notes']],
            ['name' => 'Véhicule ENG 2', 'type' => LocationType::Vehicle, 'address' => 'Dépôt des véhicules', 'notes' => self::VEHICLE_LOCATION_NOTES['Véhicule ENG 2']['notes']],
            ['name' => 'Partenaire technique Zurich', 'type' => LocationType::Offsite, 'address' => 'Hohlstrasse 500, 8048 Zurich', 'notes' => 'Partenaire agréé pour la maintenance et l’étalonnage.'],
        ];

        $this->locations = collect($locations)->mapWithKeys(fn (array $location): array => [
            $location['name'] => $this->station->locations()->create([...$location, 'type' => $location['type']->value, 'is_active' => true]),
        ]);
    }

    private function seedCategories(): void
    {
        $categories = [
            'Caméras' => '#0B6165',
            'Objectifs' => '#D97706',
            'Audio' => '#7C3AED',
            'Éclairage' => '#EAB308',
            'Machinerie' => '#64748B',
            'Contrôle vidéo' => '#2563EB',
            'Alimentation' => '#DC2626',
            'Sans-fil et communications' => '#DB2777',
            'Médias et stockage' => '#0891B2',
            'Accessoires' => '#4D7C0F',
        ];

        $this->categories = collect($categories)->mapWithKeys(fn (string $color, string $name): array => [
            $name => $this->station->equipmentCategories()->create(['name' => $name, 'color' => $color, 'is_active' => true]),
        ]);
    }

    private function seedEquipment(): void
    {
        $createdAt = now()->subDays(240);
        $equipment = collect();

        foreach ($this->equipmentBlueprints() as $blueprint) {
            for ($number = 1; $number <= $blueprint['count']; $number++) {
                $variant = $blueprint['variants'][($number - 1) % count($blueprint['variants'])];
                $assetTag = sprintf('%s-%03d', $blueprint['prefix'], $number);
                $equipment->push($this->createEquipment([
                    'equipment_category_id' => $this->categories->get($blueprint['category'])?->id,
                    'current_location_id' => $this->locations->get($blueprint['location'])?->id,
                    'asset_tag' => $assetTag,
                    'name' => sprintf('%s %02d', $variant['label'], $number),
                    'manufacturer' => $variant['manufacturer'],
                    'model' => $variant['model'],
                    'serial_number' => 'DEMO-'.$blueprint['prefix'].'-'.sprintf('%05d', 10000 + $number),
                    'description' => $blueprint['description'],
                    'condition' => $number % 9 === 0 ? EquipmentCondition::Worn : EquipmentCondition::Good,
                ], $createdAt->copy()->addMinutes($equipment->count() * 7)));
            }
        }

        $this->equipment = $equipment;
    }

    /**
     * Create an equipment item in service and record its creation in the ledger.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function createEquipment(array $attributes, ?CarbonInterface $occurredAt = null, ?User $actor = null): EquipmentItem
    {
        $item = $this->station->equipmentItems()->create([
            ...$attributes,
            'lifecycle_status' => EquipmentLifecycleStatus::Active,
            'custody_status' => EquipmentCustodyStatus::Available,
        ]);

        $this->ledger->handle(
            $this->station,
            $actor ?? $this->owner,
            LedgerEventType::EquipmentCreated,
            "Matériel {$item->asset_tag} créé",
            [[
                'equipment_item_id' => $item->id,
                'after' => $this->equipmentState($item),
            ]],
            ['occurred_at' => $occurredAt ?? now()],
        );

        return $item;
    }

    private function seedKits(): void
    {
        $usedEquipment = collect();
        $kitDefinitions = collect();

        for ($number = 1; $number <= 4; $number++) {
            $kitDefinitions->push([
                'tag' => sprintf('KIT-ENG-%02d', $number),
                'name' => "Kit caméra ENG {$number}",
                'description' => 'Ensemble prêt pour le terrain comprenant caméra, objectif, audio, contrôle vidéo et alimentation pour les reportages quotidiens.',
                'location' => 'Réserve des caméras',
                'items' => $this->takeUnusedEquipment($usedEquipment, ['Caméras' => 1, 'Objectifs' => 1, 'Audio' => 2, 'Alimentation' => 1, 'Contrôle vidéo' => 1]),
            ]);
        }

        for ($number = 1; $number <= 3; $number++) {
            $kitDefinitions->push([
                'tag' => sprintf('KIT-INT-%02d', $number),
                'name' => "Kit audio d’interview {$number}",
                'description' => 'Ensemble audio pour une interview à deux personnes, avec médias et accessoires de terrain.',
                'location' => 'Réserve audio',
                'items' => $this->takeUnusedEquipment($usedEquipment, ['Audio' => 3, 'Accessoires' => 1, 'Médias et stockage' => 1]),
            ]);
        }

        for ($number = 1; $number <= 3; $number++) {
            $kitDefinitions->push([
                'tag' => sprintf('KIT-LGT-%02d', $number),
                'name' => "Kit d’éclairage extérieur {$number}",
                'description' => 'Ensemble compact d’éclairage LED trois points avec pieds, modificateurs et alimentation.',
                'location' => 'Zone éclairage',
                'items' => $this->takeUnusedEquipment($usedEquipment, ['Éclairage' => 3, 'Machinerie' => 2, 'Alimentation' => 1]),
            ]);
        }

        $kitDefinitions->push([
            'tag' => 'KIT-COM-01',
            'name' => 'Kit de communication sans fil',
            'description' => 'Ensemble d’intercom pour la production, la régie de plateau et les caméras.',
            'location' => 'Local principal du matériel',
            'items' => $this->takeUnusedEquipment($usedEquipment, ['Sans-fil et communications' => 6, 'Alimentation' => 2]),
        ]);
        $kitDefinitions->push([
            'tag' => 'KIT-DIT-01',
            'name' => 'Kit DIT de terrain',
            'description' => 'Ensemble pour l’ingestion, la vérification, le contrôle et l’étiquetage des médias sur site.',
            'location' => 'Local principal du matériel',
            'items' => $this->takeUnusedEquipment($usedEquipment, ['Médias et stockage' => 4, 'Contrôle vidéo' => 2, 'Accessoires' => 2]),
        ]);

        $occurredAt = now()->subDays(170);
        $this->kits = $kitDefinitions->values()->map(function (array $definition, int $index) use ($occurredAt): Kit {
            $kit = $this->station->kits()->create([
                'home_location_id' => $this->locations->get($definition['location'])?->id,
                'asset_tag' => $definition['tag'],
                'name' => $definition['name'],
                'description' => $definition['description'],
            ]);
            $kit->equipmentItems()->attach($definition['items']->pluck('id')->all());
            $eventTime = $occurredAt->copy()->addHours($index * 3);

            $this->ledger->handle(
                $this->station,
                $this->owner,
                LedgerEventType::KitCreated,
                "Kit créé : {$kit->name}",
                [],
                ['kit_id' => $kit->id, 'payload' => $kit->only(['asset_tag', 'name', 'home_location_id']), 'occurred_at' => $eventTime],
            );
            $this->ledger->handle(
                $this->station,
                $this->owner,
                LedgerEventType::KitMembershipChanged,
                "Composition du kit modifiée : {$kit->name}",
                $definition['items']->map(fn (EquipmentItem $item): array => [
                    'equipment_item_id' => $item->id,
                    'before' => ['kit_id' => null],
                    'after' => ['kit_id' => $kit->id],
                ])->all(),
                ['kit_id' => $kit->id, 'occurred_at' => $eventTime->copy()->addMinute()],
            );

            return $kit->fresh('equipmentItems');
        });
    }

    private function seedReservations(): void
    {
        $localToday = now($this->station->timezone)->startOfDay();

        for ($number = 0; $number < 28; $number++) {
            $startsAt = $localToday->copy()->subDays(150 - ($number * 5))->addHours(7 + ($number % 3));
            $selection = $this->reservationSelection($number, 4 + ($number % 3));
            $this->createCompletedReservation($number, $startsAt->utc(), $selection);
        }

        for ($number = 0; $number < 4; $number++) {
            $startsAt = $localToday->copy()->subDays(10 - ($number * 2))->addHours(8);
            $endsAt = $number === 3
                ? $localToday->copy()->addHours(17)
                : $startsAt->copy()->addDays(2)->addHours(4);
            $selection = $this->equipment->slice(74 + ($number * 5), 5)->mapWithKeys(fn (EquipmentItem $item): array => [$item->id => null])->all();
            $this->createCheckedOutReservation($number, $startsAt->utc(), $endsAt->utc(), $selection);
        }

        for ($number = 0; $number < 2; $number++) {
            $startsAt = $localToday->copy()->subDays(4 - $number)->addHours(9);
            $endsAt = $number === 0
                ? $localToday->copy()->subDay()->addHours(18)
                : $localToday->copy()->addHours(16);
            $selection = $this->equipment->slice(94 + ($number * 4), 4)->mapWithKeys(fn (EquipmentItem $item): array => [$item->id => null])->all();
            $this->createReturnPendingReservation($number, $startsAt->utc(), $endsAt->utc(), $selection);
        }

        /** @var Collection<int, array<string, array{id: string, name: string}|null>> $approvedSelections */
        $approvedSelections = collect();
        for ($number = 0; $number < 12; $number++) {
            $startsAt = $localToday->copy()->addDays(2 + ($number * 3))->addHours(8 + ($number % 4));
            $selection = $number === 1
                ? $approvedSelections->get(0, [])
                : $this->reservationSelection(40 + $number, 3 + ($number % 4));
            $approvedSelections->push($selection);
            $this->createFutureReservation(
                $number,
                ReservationStatus::Approved,
                $startsAt->utc(),
                $startsAt->copy()->addHours(8 + ($number % 3) * 8)->utc(),
                $selection,
                $number === 1 ? 'Couverture partagée du studio approuvée par les opérations ; les équipes distinctes coordonneront la remise.' : null,
                now()->subDays(2)->addMinutes($number * 20),
            );
        }

        for ($number = 0; $number < 5; $number++) {
            $startsAt = $localToday->copy()->addDays(4 + ($number * 5))->addHours(9);
            $this->createFutureReservation(
                20 + $number,
                ReservationStatus::Requested,
                $startsAt->utc(),
                $startsAt->copy()->addHours(10)->utc(),
                $number === 0 ? $approvedSelections->get(0, []) : $this->reservationSelection(60 + $number, 4),
                null,
                now()->subDay()->addMinutes($number * 30),
            );
        }

        foreach ([ReservationStatus::Draft, ReservationStatus::Rejected, ReservationStatus::Cancelled] as $stateIndex => $status) {
            for ($number = 0; $number < 3; $number++) {
                $startsAt = $localToday->copy()->addDays(12 + ($stateIndex * 13) + ($number * 4))->addHours(10);
                $this->createFutureReservation(
                    30 + ($stateIndex * 10) + $number,
                    $status,
                    $startsAt->utc(),
                    $startsAt->copy()->addHours(6)->utc(),
                    $this->reservationSelection(80 + ($stateIndex * 10) + $number, 3),
                    null,
                    now()->subHours(12 - ($stateIndex * 4))->addMinutes($number * 30),
                );
            }
        }
    }

    /**
     * @param  array<string, array{id: string, name: string}|null>  $selection
     * @param  array<string, mixed>  $attributes
     * @param  array{checkout?: int, return?: int}  $odometer  Readings taken on the chassis line of a van.
     */
    private function createCompletedReservation(
        int $number,
        CarbonInterface $startsAt,
        array $selection,
        array $attributes = [],
        ?CarbonInterface $endsAt = null,
        array $odometer = [],
    ): Reservation {
        $endsAt ??= $startsAt->copy()->addHours(9 + (($number % 3) * 12));
        $createdAt = $startsAt->copy()->subDays(3);
        $reservation = $this->createReservation(
            $number,
            ReservationStatus::Completed,
            $startsAt,
            $endsAt,
            $selection,
            $createdAt,
            [
                'approved_at' => $createdAt->copy()->addHour(),
                'checked_out_at' => $startsAt,
                'completed_at' => $endsAt,
                ...$attributes,
            ],
        );
        $this->recordApproval($reservation, $createdAt->copy()->addHour());

        $checkoutItems = [];
        foreach ($reservation->items as $reservationItem) {
            $equipment = $reservationItem->equipmentItem;
            $before = $this->equipmentState($equipment);
            $equipment->update(['custody_status' => EquipmentCustodyStatus::CheckedOut]);
            $reservationItem->update(['status' => ReservationItemStatus::Returned, 'issued_at' => $startsAt, 'returned_at' => $endsAt]);
            $this->conditionReport($reservationItem, ConditionReportPhase::Checkout, $equipment->condition, $startsAt, self::REPORT_NOTES['completed_checkout'], null, $this->odometerReading($equipment, $odometer['checkout'] ?? null));
            $checkoutItems[] = ['equipment_item_id' => $equipment->id, 'before' => $before, 'after' => $this->equipmentState($equipment->fresh())];
        }
        $this->recordEquipmentEvent($reservation, LedgerEventType::EquipmentCheckedOut, "Matériel sorti pour {$reservation->title}", $checkoutItems, $startsAt);

        $returnItems = [];
        foreach ($reservation->items as $reservationItem) {
            $equipment = $reservationItem->equipmentItem->fresh();
            $before = $this->equipmentState($equipment);
            $returnLocation = $this->homeLocation($equipment);
            $equipment->update(['custody_status' => EquipmentCustodyStatus::Available, 'current_location_id' => $returnLocation?->id]);
            $this->conditionReport($reservationItem, ConditionReportPhase::ReturnAccepted, $equipment->condition, $endsAt, self::REPORT_NOTES['completed_return'], $returnLocation, $this->odometerReading($equipment, $odometer['return'] ?? null));

            $returnItems[] = ['equipment_item_id' => $equipment->id, 'before' => $before, 'after' => $this->equipmentState($equipment->fresh())];
        }
        $this->recordEquipmentEvent($reservation, LedgerEventType::ReturnAccepted, "Retour accepté pour {$reservation->title}", $returnItems, $endsAt);

        return $reservation;
    }

    /**
     * @param  array<string, array{id: string, name: string}|null>  $selection
     * @param  array<string, mixed>  $attributes
     * @param  array{checkout?: int}  $odometer  Reading taken on the chassis line of a van.
     */
    private function createCheckedOutReservation(
        int $number,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
        array $selection,
        array $attributes = [],
        array $odometer = [],
    ): Reservation {
        $createdAt = $startsAt->copy()->subDays(2);
        $reservation = $this->createReservation(
            100 + $number,
            ReservationStatus::CheckedOut,
            $startsAt,
            $endsAt,
            $selection,
            $createdAt,
            ['approved_at' => $createdAt->copy()->addHour(), 'checked_out_at' => $startsAt, ...$attributes],
        );
        $this->recordApproval($reservation, $createdAt->copy()->addHour());
        $checkoutItems = [];

        foreach ($reservation->items as $itemIndex => $reservationItem) {
            $equipment = $reservationItem->equipmentItem;

            if ($number === 1 && $itemIndex === $reservation->items->count() - 1) {
                $reservationItem->update(['status' => ReservationItemStatus::Reserved]);

                continue;
            }

            $before = $this->equipmentState($equipment);
            $equipment->update(['custody_status' => EquipmentCustodyStatus::CheckedOut]);
            $reservationItem->update(['status' => ReservationItemStatus::Issued, 'issued_at' => $startsAt]);
            $this->conditionReport($reservationItem, ConditionReportPhase::Checkout, $equipment->condition, $startsAt, self::REPORT_NOTES['managed_checkout'], null, $this->odometerReading($equipment, $odometer['checkout'] ?? null));
            $checkoutItems[] = ['equipment_item_id' => $equipment->id, 'before' => $before, 'after' => $this->equipmentState($equipment->fresh())];
        }
        $this->recordEquipmentEvent($reservation, LedgerEventType::EquipmentCheckedOut, "Matériel sorti pour {$reservation->title}", $checkoutItems, $startsAt);

        if ($number === 0) {
            $returnedItem = $reservation->items->firstOrFail();
            $equipment = $returnedItem->equipmentItem->fresh();
            $before = $this->equipmentState($equipment);
            $returnLocation = $this->homeLocation($equipment);
            $equipment->update(['custody_status' => EquipmentCustodyStatus::Available, 'current_location_id' => $returnLocation?->id]);
            $returnedItem->update(['status' => ReservationItemStatus::Returned, 'returned_at' => $startsAt->copy()->addDay()]);
            $reportTime = $startsAt->copy()->addDay();
            $this->conditionReport($returnedItem, ConditionReportPhase::ReturnAccepted, $equipment->condition, $reportTime, self::REPORT_NOTES['partial_return'], $returnLocation);
            $this->recordEquipmentEvent(
                $reservation,
                LedgerEventType::ReturnAccepted,
                "Retour partiel accepté pour {$reservation->title}",
                [['equipment_item_id' => $equipment->id, 'before' => $before, 'after' => $this->equipmentState($equipment->fresh())]],
                $reportTime,
            );
        }

        return $reservation;
    }

    /**
     * @param  array<string, array{id: string, name: string}|null>  $selection
     */
    private function createReturnPendingReservation(int $number, CarbonInterface $startsAt, CarbonInterface $endsAt, array $selection): void
    {
        $createdAt = $startsAt->copy()->subDays(2);
        $reservation = $this->createReservation(
            110 + $number,
            ReservationStatus::ReturnPending,
            $startsAt,
            $endsAt,
            $selection,
            $createdAt,
            ['approved_at' => $createdAt->copy()->addHour(), 'checked_out_at' => $startsAt],
        );
        $this->recordApproval($reservation, $createdAt->copy()->addHour());
        $checkoutItems = [];

        foreach ($reservation->items as $reservationItem) {
            $equipment = $reservationItem->equipmentItem;
            $before = $this->equipmentState($equipment);
            $equipment->update(['custody_status' => EquipmentCustodyStatus::CheckedOut]);
            $reservationItem->update(['status' => ReservationItemStatus::Issued, 'issued_at' => $startsAt]);
            $this->conditionReport($reservationItem, ConditionReportPhase::Checkout, $equipment->condition, $startsAt, self::REPORT_NOTES['self_checkout']);
            $checkoutItems[] = ['equipment_item_id' => $equipment->id, 'before' => $before, 'after' => $this->equipmentState($equipment->fresh())];
        }
        $this->recordEquipmentEvent($reservation, LedgerEventType::EquipmentCheckedOut, "Matériel sorti pour {$reservation->title}", $checkoutItems, $startsAt);

        $returnItems = [];
        $reportedAt = $endsAt->copy()->subMinutes(20);
        foreach ($reservation->items as $reservationItem) {
            $equipment = $reservationItem->equipmentItem->fresh();
            $before = $this->equipmentState($equipment);
            $returnLocation = $number === 0 ? $this->locations->get('Plateau du studio A') : $this->homeLocation($equipment);
            $equipment->update([
                'custody_status' => EquipmentCustodyStatus::PendingInspection,
                'current_location_id' => $returnLocation?->id,
            ]);
            $reservationItem->update(['status' => ReservationItemStatus::ReturnReported]);
            $this->conditionReport($reservationItem, ConditionReportPhase::ReturnReported, $equipment->condition, $reportedAt, self::REPORT_NOTES['pending_return'], $returnLocation);
            $returnItems[] = ['equipment_item_id' => $equipment->id, 'before' => $before, 'after' => $this->equipmentState($equipment->fresh())];
        }
        $this->recordEquipmentEvent($reservation, LedgerEventType::ReturnReported, "Retour signalé pour {$reservation->title}", $returnItems, $reportedAt);
    }

    /**
     * @param  array<string, array{id: string, name: string}|null>  $selection
     * @param  array<string, mixed>  $attributes
     */
    private function createFutureReservation(
        int $number,
        ReservationStatus $status,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
        array $selection,
        ?string $overrideReason,
        CarbonInterface $createdAt,
        array $attributes = [],
    ): Reservation {
        if (in_array($status, [ReservationStatus::Approved, ReservationStatus::Cancelled], true)) {
            $attributes['approved_at'] = $createdAt->copy()->addHour();
        }

        if ($status === ReservationStatus::Rejected) {
            $attributes['rejection_reason'] = 'L’ensemble demandé entre en conflit avec une couverture prioritaire en studio.';
        }

        if ($status === ReservationStatus::Cancelled) {
            $attributes['cancellation_reason'] = 'La date de production a été déplacée hors de la période de planification actuelle.';
        }

        if ($overrideReason !== null) {
            $attributes['conflict_override_reason'] = $overrideReason;
        }

        $reservation = $this->createReservation($number, $status, $startsAt, $endsAt, $selection, $createdAt, $attributes);

        if (in_array($status, [ReservationStatus::Approved, ReservationStatus::Cancelled], true)) {
            $this->recordApproval($reservation, $createdAt->copy()->addHour());
        }

        if ($overrideReason !== null) {
            $this->recordEquipmentEvent(
                $reservation,
                LedgerEventType::ConflictOverridden,
                "Dérogation au conflit pour la réservation {$reservation->title}",
                $this->ledgerItems($reservation),
                $createdAt->copy()->addMinutes(65),
                ['reason' => $overrideReason],
            );
        }

        if ($status === ReservationStatus::Rejected) {
            $this->recordEquipmentEvent(
                $reservation,
                LedgerEventType::ReservationRejected,
                "Réservation refusée : {$reservation->title}",
                $this->ledgerItems($reservation),
                $createdAt->copy()->addHours(2),
                ['reason' => $reservation->rejection_reason],
            );
        }

        if ($status === ReservationStatus::Cancelled) {
            $this->recordEquipmentEvent(
                $reservation,
                LedgerEventType::ReservationCancelled,
                "Réservation annulée : {$reservation->title}",
                $this->ledgerItems($reservation),
                $createdAt->copy()->addHours(2),
                ['reason' => $reservation->cancellation_reason],
            );
        }

        return $reservation;
    }

    /**
     * Members book for themselves; every third reservation is booked by a manager on behalf of its
     * responsible person. Self-service handoff is only used for people allowed to self-serve.
     *
     * @param  array<string, array{id: string, name: string}|null>  $selection
     * @param  array<string, mixed>  $attributes  Overrides of the generated reservation columns.
     */
    private function createReservation(
        int $number,
        ReservationStatus $status,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
        array $selection,
        CarbonInterface $createdAt,
        array $attributes = [],
    ): Reservation {
        $bookedByManager = $number % 3 === 0;
        $responsible = $this->users->get($number % $this->users->count(), $this->owner);
        $requestedBy = $bookedByManager ? $this->users->get(1 + (intdiv($number, 3) % 2), $this->owner) : $responsible;
        $titles = [
            'Reportage pour le journal du soir', 'Enregistrement d’une interview en studio', 'Couverture sportive régionale', 'Tournage documentaire en extérieur',
            'Sujet culturel en direct', 'Extérieur de l’émission matinale', 'Couverture d’une conférence de presse', 'Interview pour un portrait d’entreprise',
            'Contribution au plateau électoral', 'Production d’un sujet météo', 'Permanence pour l’actualité urgente', 'Enregistrement d’une session musicale',
        ];
        $destinations = [
            'Centre-ville de Zurich', 'Studio A', 'Palais fédéral, Berne', 'Stade du Letzigrund', 'Lac de Zurich', 'Centre de conférences de Bâle',
            'Bureau de Genève', 'Vieille ville de Lucerne', 'Gare centrale de Zurich', 'Bureau de production de Winterthour', 'Aéroport de Zurich', 'Site de Montreux',
        ];

        $reservation = $this->station->reservations()->create([
            'requested_by_id' => $requestedBy->id,
            'responsible_user_id' => $responsible->id,
            'approved_by_id' => in_array($status, [ReservationStatus::Approved, ReservationStatus::CheckedOut, ReservationStatus::ReturnPending, ReservationStatus::Completed, ReservationStatus::Cancelled], true) ? $this->owner->id : null,
            'title' => $titles[$number % count($titles)].' #'.sprintf('%02d', $number + 1),
            'purpose' => self::PURPOSE_PREFIX.$titles[$number % count($titles)].'. Comprend la préparation, l’utilisation sur le terrain et une remise documentée.',
            'destination' => $destinations[$number % count($destinations)],
            'handoff_mode' => $bookedByManager && $responsible->canSelfServiceFor($this->station) ? HandoffMode::SelfService : HandoffMode::Manager,
            'status' => $status,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            ...$attributes,
        ]);

        foreach ($selection as $equipmentId => $sourceKit) {
            $reservation->items()->create([
                'equipment_item_id' => $equipmentId,
                'source_kit_id' => $sourceKit['id'] ?? null,
                'source_kit_name' => $sourceKit['name'] ?? null,
                'status' => ReservationItemStatus::Reserved,
            ]);
        }

        $reservation->load('items.equipmentItem', 'requestedBy');
        $this->recordEquipmentEvent(
            $reservation,
            LedgerEventType::ReservationCreated,
            "Réservation créée : {$reservation->title}",
            $this->ledgerItems($reservation),
            $createdAt,
            [
                'after' => $reservation->only(['title', 'starts_at', 'ends_at', 'destination', 'status']),
                ...($reservation->vehicle_id === null ? [] : ['vehicle_id' => $reservation->vehicle_id]),
            ],
            $reservation->requestedBy,
        );

        return $reservation;
    }

    /**
     * Ordinary maintenance history, open repairs and missing equipment. Repairs and losses only hit
     * equipment that belongs to no kit and that no open reservation expects, so every kit stays bookable.
     */
    private function seedEquipmentIssues(): void
    {
        $spares = $this->unattachedSpares();
        $repairs = $this->takeFromPool($spares, 5, ['Caméras', 'Éclairage', 'Contrôle vidéo', 'Sans-fil et communications', 'Machinerie', 'Objectifs', 'Médias et stockage']);
        $losses = $this->takeFromPool($spares, 2, ['Accessoires', 'Médias et stockage', 'Sans-fil et communications']);
        $this->retirementCandidates = $this->takeFromPool($spares, 3, ['Alimentation', 'Machinerie', 'Éclairage', 'Caméras', 'Objectifs']);
        $taken = $repairs->merge($losses)->merge($this->retirementCandidates)->pluck('id')->all();
        $serviced = $this->equipment
            ->map(fn (EquipmentItem $item): ?EquipmentItem => $item->fresh())
            ->filter(fn (?EquipmentItem $item): bool => $item !== null
                && $item->custody_status === EquipmentCustodyStatus::Available
                && ! in_array($item->id, $taken, true))
            ->take(6)
            ->values();
        $occurredAt = now()->subHours(2);
        $manager = $this->users->get(1, $this->owner);

        foreach ($serviced as $number => $equipment) {
            $before = $this->equipmentState($equipment);
            $equipment->update(['condition' => EquipmentCondition::DamagedUsable, 'lifecycle_status' => EquipmentLifecycleStatus::Maintenance]);
            $issue = $this->createIssue($equipment, EquipmentIssueType::Maintenance, 'Défaut intermittent du connecteur détecté lors de l’inspection programmée sur banc.', $occurredAt->copy()->addMinutes($number * 5));
            $this->recordIssueOpened($issue, $before, $this->equipmentState($equipment->fresh()), $issue->opened_at);

            $maintenanceState = $this->equipmentState($equipment->fresh());
            $equipment->update([
                'condition' => EquipmentCondition::Good,
                'lifecycle_status' => EquipmentLifecycleStatus::Active,
                'current_location_id' => $this->homeLocation($equipment)?->id,
            ]);
            $issue->update([
                'status' => EquipmentIssueStatus::Resolved,
                'resolved_by_id' => $manager->id,
                'resolution_notes' => 'Connecteur remplacé, testé sous contrainte et matériel remis en service.',
                'resolved_at' => $issue->opened_at->copy()->addMinutes(20),
            ]);
            $this->ledger->handle(
                $this->station,
                $manager,
                LedgerEventType::IssueResolved,
                "Incident résolu pour {$equipment->asset_tag}",
                [['equipment_item_id' => $equipment->id, 'before' => $maintenanceState, 'after' => $this->equipmentState($equipment->fresh())]],
                ['payload' => ['resolution_notes' => $issue->resolution_notes], 'occurred_at' => $issue->resolved_at],
            );
        }

        foreach ($repairs as $number => $equipment) {
            $before = $this->equipmentState($equipment);
            $isDamage = $number < 3;
            $equipment->update([
                'condition' => $isDamage ? EquipmentCondition::DamagedUsable : EquipmentCondition::Unusable,
                'lifecycle_status' => EquipmentLifecycleStatus::Maintenance,
                'current_location_id' => $this->locations->get('Partenaire technique Zurich')?->id,
            ]);
            $issue = $this->createIssue(
                $equipment,
                $isDamage ? EquipmentIssueType::Damage : EquipmentIssueType::Maintenance,
                self::REPAIR_DESCRIPTIONS[$isDamage ? 'damage' : 'maintenance'],
                now()->subDays(1 + ($number * 2))->subHours(3),
            );
            $this->recordIssueOpened($issue, $before, $this->equipmentState($equipment->fresh()), $issue->opened_at);
        }

        foreach ($losses as $number => $equipment) {
            $before = $this->equipmentState($equipment);
            $equipment->update([
                'condition' => EquipmentCondition::Missing,
                'lifecycle_status' => EquipmentLifecycleStatus::Missing,
                'current_location_id' => null,
            ]);
            $issue = $this->createIssue($equipment, EquipmentIssueType::Missing, 'Le matériel était absent lors du rapprochement hebdomadaire des kits.', now()->subMinutes(35 - ($number * 5)));
            $this->recordIssueOpened($issue, $before, $this->equipmentState($equipment->fresh()), $issue->opened_at);
        }
    }

    private function seedRetiredEquipment(): void
    {
        foreach ($this->retirementCandidates->values() as $index => $equipment) {
            $before = $this->equipmentState($equipment);
            $retiredAt = now()->subMinutes(15 - ($index * 3));
            $equipment->update([
                'lifecycle_status' => EquipmentLifecycleStatus::Retired,
                'retired_at' => $retiredAt,
            ]);
            $this->ledger->handle(
                $this->station,
                $this->owner,
                LedgerEventType::EquipmentRetired,
                "Matériel {$equipment->asset_tag} retiré du service",
                [['equipment_item_id' => $equipment->id, 'before' => $before, 'after' => $this->equipmentState($equipment->fresh())]],
                ['payload' => ['reason' => 'Fin de la durée de vie prise en charge.'], 'occurred_at' => $retiredAt],
            );
        }
    }

    /**
     * Pool equipment in service and available that belongs to no kit and that no open reservation expects.
     *
     * @return Collection<int, EquipmentItem>
     */
    private function unattachedSpares(): Collection
    {
        $kitMembers = DB::table('kit_items')->pluck('equipment_item_id')->map(fn (mixed $id): string => (string) $id)->all();
        $expected = ReservationItem::query()
            ->whereHas('reservation', fn (Builder $query) => $query
                ->where('station_id', $this->station->id)
                ->whereIn('status', self::OPEN_STATUSES))
            ->pluck('equipment_item_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();

        return $this->equipment
            ->map(fn (EquipmentItem $item): ?EquipmentItem => $item->fresh('category'))
            ->filter(fn (?EquipmentItem $item): bool => $item !== null
                && $item->custody_status === EquipmentCustodyStatus::Available
                && $item->lifecycle_status === EquipmentLifecycleStatus::Active
                && ! in_array($item->id, $kitMembers, true)
                && ! in_array($item->id, $expected, true))
            ->values();
    }

    /**
     * Take items out of the pool, one per category in order of preference, then from the end of the pool
     * (accessories and consumables rather than cameras).
     *
     * @param  Collection<int, EquipmentItem>  $pool
     * @param  list<string>  $categories
     * @return Collection<int, EquipmentItem>
     */
    private function takeFromPool(Collection $pool, int $count, array $categories): Collection
    {
        $taken = collect();

        foreach ([...$categories, null] as $category) {
            while ($taken->count() < $count) {
                $key = $category === null
                    ? $pool->keys()->last()
                    : $pool->search(fn (EquipmentItem $item): bool => $item->category?->name === $category);
                $item = $key === false || $key === null ? null : $pool->pull($key);

                if (! $item instanceof EquipmentItem) {
                    break;
                }

                $taken->push($item);

                if ($category !== null) {
                    break;
                }
            }
        }

        return $taken->values();
    }

    /**
     * Catalogue values, vans, productions and maintenance plans. Every step is idempotent: it only adds
     * what the station does not have yet.
     */
    private function seedProductionLayer(): void
    {
        $this->ensureCategory(self::CONTROL_ROOM_CATEGORY, '#9333EA');
        $this->ensureCategory(SaveVehicle::CATEGORY_NAME, '#475569');
        $this->fillCatalogValues();
        $this->documentOpenRepairs();

        if (! $this->station->vehicles()->exists()) {
            $this->seedVehicles();
        }

        if (! $this->station->productions()->exists()) {
            $this->seedProductions();
        }

        if (! $this->station->maintenancePlans()->exists()) {
            $this->seedMaintenancePlans();
        }
    }

    /**
     * Rebuild the in-memory references of a station seeded earlier.
     */
    private function loadExistingWorkspace(): void
    {
        $emails = array_column(self::MEMBERS, 'email');
        $users = User::query()->whereIn('email', $emails)->get()->keyBy('email');
        $this->users = collect($emails)->map(fn (string $email): ?User => $users->get($email))->filter()->values();
        $this->locations = $this->station->locations()->get()->keyBy('name');
        $this->categories = $this->station->equipmentCategories()->get()->keyBy('name');
        $this->equipment = $this->station->equipmentItems()->where('serial_number', 'like', 'DEMO-%')->orderBy('asset_tag')->get();
        $this->kits = $this->station->kits()->get();
    }

    /**
     * Bring a station seeded by an earlier version of this seeder in line with the application rules.
     * Every fix only touches what is still wrong, so running it again changes nothing.
     */
    private function tidyExistingWorkspace(): void
    {
        $this->station->locations()
            ->where('name', 'Plateau du studio A')
            ->where('type', LocationType::Storage)
            ->update(['type' => LocationType::Studio]);

        foreach (self::VEHICLE_LOCATION_NOTES as $name => $notes) {
            $this->station->locations()->where('name', $name)->where('notes', $notes['legacy'])->update(['notes' => $notes['notes']]);
        }

        $this->locations = $this->station->locations()->get()->keyBy('name');
        $this->tidyReservationRequesters();
        $this->tidyKits();
        $this->moveStrayEquipmentOutOfVehicles();
    }

    /**
     * Members book for themselves only, and self-service handoff needs a responsible person allowed to self-serve.
     */
    private function tidyReservationRequesters(): void
    {
        $memberships = $this->station->users()->get();
        $managerIds = $memberships->filter(fn (User $user): bool => $user->managesStation($this->station))->pluck('id')->all();
        $selfServiceIds = $memberships->filter(fn (User $user): bool => $user->canSelfServiceFor($this->station))->pluck('id')->all();
        $seeded = fn () => $this->station->reservations()->where('purpose', 'like', self::PURPOSE_PREFIX.'%');

        $seeded()
            ->whereNotIn('requested_by_id', $managerIds)
            ->whereColumn('requested_by_id', '!=', 'responsible_user_id')
            ->update(['requested_by_id' => DB::raw('responsible_user_id')]);
        $seeded()
            ->where('handoff_mode', HandoffMode::SelfService)
            ->whereNotIn('responsible_user_id', $selfServiceIds)
            ->update(['handoff_mode' => HandoffMode::Manager]);
    }

    /**
     * Retired or missing equipment leaves its kit (replaced by a spare of the same category when there is
     * one), and a kit is no longer stored in a van: a van's cargo space only holds its fitted loadout.
     */
    private function tidyKits(): void
    {
        $kits = $this->station->kits()
            ->whereNull('archived_at')
            ->where('is_indivisible', false)
            ->with(['homeLocation', 'equipmentItems.category'])
            ->orderBy('asset_tag')
            ->get();

        foreach ($kits as $kit) {
            $broken = $kit->equipmentItems->filter(fn (EquipmentItem $item): bool => in_array(
                $item->lifecycle_status,
                [EquipmentLifecycleStatus::Retired, EquipmentLifecycleStatus::Missing],
                true,
            ));
            $storedInVan = $kit->homeLocation?->type === LocationType::Vehicle;

            if ($broken->isEmpty() && ! $storedInVan) {
                continue;
            }

            $memberIds = array_values($kit->equipmentItems->diff($broken)->pluck('id')->map(fn (mixed $id): string => (string) $id)->all());

            foreach ($broken as $item) {
                $spare = $this->spareItems((string) $item->category?->name, 1, now(), now()->addYears(5), $memberIds)->first();

                if ($spare !== null) {
                    $memberIds[] = $spare->id;
                }
            }

            app(SaveKit::class)->handle($this->station, $this->owner, [
                'asset_tag' => $kit->asset_tag,
                'name' => $kit->name,
                'description' => $kit->description,
                'home_location_id' => $storedInVan
                    ? $this->categoryHome($kit->equipmentItems->first()?->category?->name)?->id
                    : $kit->home_location_id,
                'equipment_item_ids' => $memberIds,
            ], $kit);
        }
    }

    /**
     * Pool equipment left in a van's cargo space goes back to its store.
     */
    private function moveStrayEquipmentOutOfVehicles(): void
    {
        $vehicleLocationIds = $this->station->locations()->where('type', LocationType::Vehicle)->pluck('id');

        $this->station->equipmentItems()
            ->whereIn('current_location_id', $vehicleLocationIds)
            ->where('custody_status', EquipmentCustodyStatus::Available)
            ->whereDoesntHave('kits', fn (Builder $query) => $query->where('is_indivisible', true))
            ->whereDoesntHave('vehicle')
            ->with('category')
            ->orderBy('asset_tag')
            ->get()
            ->each(fn (EquipmentItem $item) => app(SaveEquipmentItem::class)->handle(
                $this->station,
                $this->owner,
                ['current_location_id' => $this->categoryHome($item->category?->name)?->id],
                $item,
            ));
    }

    private function ensureCategory(string $name, string $color): void
    {
        $category = $this->station->equipmentCategories()->firstOrCreate(['name' => $name], ['color' => $color, 'is_active' => true]);
        $this->categories->put($name, $category);
    }

    /**
     * Acquisition date, purchase and replacement values, warranty, supplier and invoice of the pool
     * equipment that has none yet.
     */
    private function fillCatalogValues(): void
    {
        $this->station->equipmentItems()
            ->where('serial_number', 'like', 'DEMO-%')
            ->whereNull('purchase_price_cents')
            ->whereNull('acquired_on')
            ->orderBy('asset_tag')
            ->get()
            ->each(function (EquipmentItem $item): void {
                $values = $this->catalogValues($item->asset_tag, (string) $item->model);

                if ($values !== null) {
                    $item->update($values);
                }
            });
    }

    /**
     * Deterministic catalogue values (CHF) of an item, derived from its model and asset tag.
     *
     * @return array{acquired_on: string, purchase_price_cents: int, replacement_value_cents: int, warranty_until: string, supplier: string, invoice_reference: string}|null
     */
    private function catalogValues(string $assetTag, string $model, ?CarbonInterface $acquiredOn = null): ?array
    {
        $catalog = self::CATALOG_VALUES[$model] ?? null;

        if ($catalog === null) {
            return null;
        }

        [$price, $supplier] = $catalog;
        $hash = crc32($assetTag);
        $acquiredOn ??= now($this->station->timezone)->startOfDay()->subDays(420 + ($hash % 1000));
        $warrantyMonths = in_array(Str::before($assetTag, '-'), ['CAM', 'LEN', 'CR1'], true) ? 36 : 24;

        return [
            'acquired_on' => $acquiredOn->toDateString(),
            'purchase_price_cents' => $price * 100,
            'replacement_value_cents' => (int) round($price * (92 + ($hash % 26)) / 1000) * 1000,
            'warranty_until' => $acquiredOn->copy()->addMonthsNoOverflow($warrantyMonths)->toDateString(),
            'supplier' => $supplier,
            'invoice_reference' => sprintf('FA-%d-%04d', $acquiredOn->year, 1000 + ($hash % 9000)),
        ];
    }

    /**
     * Work-order details (vendor, planning, expected return and cost) of the repairs opened by this seeder.
     */
    private function documentOpenRepairs(): void
    {
        $manager = $this->member('sophie.keller@example.com');
        $timezone = $this->station->timezone;
        $plans = [
            ['back_after_days' => 12, 'cost' => 650, 'note' => null],
            ['back_after_days' => 21, 'cost' => 2900, 'note' => null],
            ['back_after_days' => 4, 'cost' => 1250, 'note' => 'Pièce de rechange commandée chez le fabricant, livraison retardée.'],
            ['back_after_days' => 10, 'cost' => null, 'note' => 'Devis demandé, en attente du retour du partenaire.'],
            ['back_after_days' => 7, 'cost' => 480, 'note' => null],
        ];

        $issues = $this->station->equipmentIssues()
            ->where('status', EquipmentIssueStatus::Open)
            ->whereIn('type', [EquipmentIssueType::Damage, EquipmentIssueType::Maintenance])
            ->whereIn('description', array_values(self::REPAIR_DESCRIPTIONS))
            ->whereNull('vendor')
            ->whereNull('expected_back_on')
            ->with('equipmentItem')
            ->orderBy('opened_at')
            ->orderBy('id')
            ->get();

        foreach ($issues->values() as $index => $issue) {
            $plan = $plans[$index % count($plans)];
            $openedOn = $issue->opened_at->copy()->setTimezone($timezone)->startOfDay();

            app(UpdateEquipmentIssueDetails::class)->handle($issue, $manager, [
                'expected_back_on' => $openedOn->copy()->addDays($plan['back_after_days'])->toDateString(),
                'scheduled_for' => $openedOn->copy()->addDay()->toDateString(),
                'vendor' => $issue->equipmentItem->manufacturer === 'Sony' ? 'Sony Professional Services' : 'Partenaire technique Zurich',
                'cost_cents' => $plan['cost'] === null ? null : $plan['cost'] * 100,
                'note' => $plan['note'],
            ]);
        }
    }

    /**
     * The two production vans in service (OB van and reportage van) and an archived van, created like a
     * manager would: chassis, cargo space and indivisible loadout through SaveVehicle, then the values.
     */
    private function seedVehicles(): void
    {
        $actor = $this->member('marco.rossi@example.com');
        $registeredAt = now()->subDays(180);

        foreach ($this->vehicleBlueprints() as $index => $blueprint) {
            if ($this->station->equipmentItems()->where('asset_tag', $blueprint['chassis']['asset_tag'])->exists()) {
                continue;
            }

            $vehicle = $this->at($registeredAt->copy()->addHours($index * 2), function () use ($actor, $blueprint): Vehicle {
                $location = $this->cargoLocation($blueprint['location']);
                $acquiredOn = now($this->station->timezone)->startOfDay()->subDays($blueprint['acquired_days_ago']);
                $fitted = collect($blueprint['fitted'])->map(fn (array $item): EquipmentItem => $this->createEquipment([
                    'equipment_category_id' => $this->categories->get($item['category'])?->id,
                    'current_location_id' => $location?->id,
                    'asset_tag' => $item['tag'],
                    'name' => $item['name'],
                    'manufacturer' => $item['manufacturer'],
                    'model' => $item['model'],
                    'serial_number' => 'DEMO-'.$item['tag'],
                    'description' => $item['description'],
                    'condition' => EquipmentCondition::Good,
                    ...($this->catalogValues($item['tag'], $item['model'], $acquiredOn) ?? []),
                ], now(), $actor));

                $vehicle = app(SaveVehicle::class)->handle($this->station, $actor, [
                    'plate' => $blueprint['plate'],
                    'vin' => $blueprint['vin'],
                    'seats' => $blueprint['seats'],
                    'payload_kg' => $blueprint['payload_kg'],
                    'license_category' => $blueprint['license_category'],
                    'fuel_type' => 'diesel',
                    'odometer_km' => $blueprint['odometer_km'],
                    'notes' => $blueprint['notes'],
                    'location_id' => $location?->id,
                    'chassis' => [
                        ...$blueprint['chassis'],
                        'serial_number' => $blueprint['vin'],
                        'acquired_on' => $acquiredOn->toDateString(),
                    ],
                    'fitted_equipment_item_ids' => $fitted->pluck('id')->all(),
                ]);

                app(SaveEquipmentItem::class)->handle(
                    $this->station,
                    $actor,
                    $this->catalogValues($blueprint['chassis']['asset_tag'], $blueprint['chassis']['model'], $acquiredOn) ?? [],
                    $vehicle->equipmentItem,
                );

                return $vehicle;
            });

            if ($blueprint['archived']) {
                $this->at(now()->subDays(45), function () use ($vehicle, $actor): void {
                    app(ArchiveVehicle::class)->handle($vehicle, $actor);
                    app(RetireEquipmentItem::class)->handle($vehicle->equipmentItem, $actor);
                    $vehicle->location?->update(['is_active' => false]);
                });
            }
        }

        $this->locations = $this->station->locations()->get()->keyBy('name');
    }

    /**
     * The vehicle location used as cargo space of a new van: the seeded one when it is still free, created
     * when the station has none by that name. Null lets SaveVehicle create one named after the plate.
     */
    private function cargoLocation(string $name): ?Location
    {
        $location = $this->locations->get($name) ?? $this->station->locations()->create([
            'name' => $name,
            'type' => LocationType::Vehicle,
            'address' => 'Dépôt des véhicules',
            'notes' => 'Espace de chargement du véhicule.',
            'is_active' => true,
        ]);

        return $location->type === LocationType::Vehicle && ! $location->vehicle()->exists() ? $location : null;
    }

    /**
     * The productions of the station, the seeded reservations that belong to them and the bookings of
     * the vans (with their extra load and odometer readings).
     */
    private function seedProductions(): void
    {
        $today = now($this->station->timezone)->startOfDay();
        $productions = collect($this->productionBlueprints())->mapWithKeys(fn (array $blueprint, string $key): array => [
            $key => app(SaveProduction::class)->handle($this->station, $this->member($blueprint['created_by']), [
                'code' => $blueprint['code'],
                'name' => $blueprint['name'],
                'client' => $blueprint['client'],
                'status' => $blueprint['status']->value,
                'starts_on' => $today->copy()->addDays($blueprint['starts'])->toDateString(),
                'ends_on' => $today->copy()->addDays($blueprint['ends'])->toDateString(),
                'location_name' => $blueprint['location_name'],
                'location_address' => $blueprint['location_address'],
                'lead_user_id' => $this->member($blueprint['lead'])->id,
                'notes' => $blueprint['notes'],
                'crew' => array_map(
                    fn (string $email, string $role): array => ['user_id' => $this->member($email)->id, 'role_label' => $role],
                    array_keys($blueprint['crew']),
                    $blueprint['crew'],
                ),
            ]),
        ]);

        $this->linkReservationsToProductions($productions);
        $this->seedVanBookings($productions, $today);
    }

    /**
     * Attach the seeded reservations to the production their title and dates belong to.
     *
     * @param  Collection<string, Production>  $productions
     */
    private function linkReservationsToProductions(Collection $productions): void
    {
        $timezone = $this->station->timezone;
        $reservations = $this->station->reservations()
            ->whereNull('production_id')
            ->where('purpose', 'like', self::PURPOSE_PREFIX.'%')
            ->orderBy('starts_at')
            ->get();

        foreach ($reservations as $reservation) {
            $key = $reservation->status === ReservationStatus::Cancelled
                ? 'festival'
                : collect(self::PRODUCTION_TITLES)->search(fn (array $titles): bool => Str::startsWith($reservation->title, $titles));
            $production = is_string($key) ? $productions->get($key) : null;
            $startsOn = $reservation->starts_at->copy()->setTimezone($timezone)->toDateString();

            if ($production !== null
                && $startsOn >= $production->starts_on->toDateString()
                && $startsOn <= $production->ends_on->toDateString()) {
                $reservation->update(['production_id' => $production->id]);
            }
        }
    }

    /**
     * The OB van went to a concert, is booked for the election night and is now at the hockey game; the
     * reportage van covered a news day and is booked for tomorrow's journal. The future booking is made
     * before the current checkout so that both can carry the same extra load.
     *
     * @param  Collection<string, Production>  $productions
     */
    private function seedVanBookings(Collection $productions, CarbonInterface $today): void
    {
        $obVan = $this->bookableVehicle(self::OB_VAN_PLATE);
        $marco = $this->member('marco.rossi@example.com');
        $sophie = $this->member('sophie.keller@example.com');
        $jonas = $this->member('jonas.frei@example.com');

        if ($obVan !== null) {
            $odometer = $obVan->odometer_km;
            $this->bookVehicle(200, $obVan, ReservationStatus::Completed, $today->copy()->subDays(24)->addHours(12), $today->copy()->subDays(23)->addHours(1)->addMinutes(30), [
                ['Objectifs', 3, 'CN7x17 KAS S'], ['Machinerie', 3, 'Flowtech 75'], ['Éclairage', 2, 'SkyPanel S60-C'],
            ], [
                'production_id' => $productions->get('concert')?->id,
                'title' => 'Concert symphonique – car régie 1',
                'purpose' => self::PURPOSE_PREFIX.'la captation en direct du concert symphonique : car régie avec sa dotation fixe, objectifs broadcast, trépieds et éclairage d’appoint de la nef.',
                'destination' => 'Cathédrale de Lausanne',
                'requested_by_id' => $marco->id,
                'responsible_user_id' => $marco->id,
            ], ['checkout' => $odometer, 'return' => $odometer + 452]);

            $this->bookVehicle(201, $obVan->refresh(), ReservationStatus::Approved, $today->copy()->addDays(18)->addHours(12), $today->copy()->addDays(19)->addHours(2), [
                ['Objectifs', 3, 'CN7x17 KAS S'], ['Machinerie', 3, 'Flowtech 75'], ['Éclairage', 2, 'SkyPanel S60-C'], ['Sans-fil et communications', 2, 'R7'],
            ], [
                'production_id' => $productions->get('election')?->id,
                'title' => 'Soirée électorale – plateau extérieur au Palais fédéral',
                'purpose' => self::PURPOSE_PREFIX.'le plateau extérieur de la soirée électorale : car régie avec sa dotation fixe, objectifs, trépieds, éclairage du plateau et radios de coordination.',
                'destination' => 'Palais fédéral, Berne',
                'requested_by_id' => $sophie->id,
                'responsible_user_id' => $marco->id,
            ]);

            $this->bookVehicle(202, $obVan->refresh(), ReservationStatus::CheckedOut, $today->copy()->subDay()->addHours(7), $today->copy()->addDay()->addHours(20), [
                ['Objectifs', 3, 'CN7x17 KAS S'], ['Machinerie', 3, 'Flowtech 75'], ['Sans-fil et communications', 1, 'Bolt 6 LT'], ['Contrôle vidéo', 1, 'Cine 7'],
            ], [
                'production_id' => $productions->get('hockey')?->id,
                'title' => 'Hockey HCD – ZSC : car régie 1',
                'purpose' => self::PURPOSE_PREFIX.'la retransmission en direct du match : car régie avec sa dotation fixe, objectifs broadcast, trépieds, liaison vidéo sans fil et moniteur de bord de glace.',
                'destination' => 'Patinoire de Davos',
                'requested_by_id' => $marco->id,
                'responsible_user_id' => $jonas->id,
            ], ['checkout' => $obVan->odometer_km]);
        }

        $engVan = $this->bookableVehicle(self::ENG_VAN_PLATE);

        if ($engVan !== null) {
            $pierre = $this->member('pierre.dubois@example.com');
            $nadia = $this->member('nadia.benali@example.com');
            $odometer = $engVan->odometer_km;
            $this->bookVehicle(203, $engVan, ReservationStatus::Completed, $today->copy()->subDays(6)->addHours(6)->addMinutes(30), $today->copy()->subDays(6)->addHours(19)->addMinutes(30), [
                ['Éclairage', 1, 'LS 600d Pro'],
            ], [
                'production_id' => $productions->get('news')?->id,
                'title' => 'Journal du soir – direct depuis Bâle',
                'purpose' => self::PURPOSE_PREFIX.'le direct du journal du soir depuis Bâle : véhicule de reportage avec sa transmission LiveU et un panneau LED supplémentaire.',
                'destination' => 'Centre de conférences de Bâle',
                'requested_by_id' => $pierre->id,
                'responsible_user_id' => $pierre->id,
            ], ['checkout' => $odometer, 'return' => $odometer + 185]);

            $this->bookVehicle(204, $engVan->refresh(), ReservationStatus::Approved, $today->copy()->addDay()->addHours(6), $today->copy()->addDay()->addHours(20), [
                ['Éclairage', 1, 'LS 600d Pro'],
            ], [
                'production_id' => $productions->get('news')?->id,
                'title' => 'Journal du soir – sujet régional à Lucerne',
                'purpose' => self::PURPOSE_PREFIX.'un sujet régional du journal du soir : véhicule de reportage et un projecteur LED d’appoint.',
                'destination' => 'Vieille ville de Lucerne',
                'requested_by_id' => $nadia->id,
                'responsible_user_id' => $nadia->id,
            ]);
        }
    }

    /**
     * Book a van (its whole loadout kit) with extra load from the pool, then play the booking up to its status.
     *
     * @param  list<array{0: string, 1: int, 2: string}>  $extras  Category, count and model of the extra load.
     * @param  array<string, mixed>  $attributes
     * @param  array{checkout?: int, return?: int}  $odometer
     */
    private function bookVehicle(
        int $number,
        Vehicle $vehicle,
        ReservationStatus $status,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
        array $extras,
        array $attributes,
        array $odometer = [],
    ): void {
        $kit = $vehicle->kit;

        if ($kit === null) {
            return;
        }

        $startsAt = $startsAt->copy()->utc();
        $endsAt = $endsAt->copy()->utc();
        $selection = $kit->equipmentItems()->orderBy('asset_tag')->get()
            ->mapWithKeys(fn (EquipmentItem $item): array => [$item->id => ['id' => $kit->id, 'name' => $kit->name]])
            ->all();
        $picked = [];

        foreach ($extras as [$category, $count, $model]) {
            foreach ($this->spareItems($category, $count, $startsAt, $endsAt, $picked, $model) as $item) {
                $picked[] = $item->id;
                $selection[$item->id] = null;
            }
        }

        $attributes = [...$attributes, 'vehicle_id' => $vehicle->id, 'handoff_mode' => HandoffMode::Manager];

        match ($status) {
            ReservationStatus::Completed => $this->createCompletedReservation($number, $startsAt, $selection, $attributes, $endsAt, $odometer),
            ReservationStatus::CheckedOut => $this->createCheckedOutReservation($number, $startsAt, $endsAt, $selection, $attributes, $odometer),
            default => $this->createFutureReservation($number, $status, $startsAt, $endsAt, $selection, null, now()->subDays(3), $attributes),
        };
    }

    /**
     * A van in service whose chassis and loadout are all in the store, ready to be booked.
     */
    private function bookableVehicle(string $plate): ?Vehicle
    {
        $vehicle = $this->station->vehicles()->where('plate', $plate)->whereNull('archived_at')->with('kit.equipmentItems')->first();

        if ($vehicle === null || $vehicle->kit === null) {
            return null;
        }

        $ready = $vehicle->kit->equipmentItems->every(fn (EquipmentItem $item): bool => $item->custody_status === EquipmentCustodyStatus::Available
            && $item->lifecycle_status === EquipmentLifecycleStatus::Active);

        return $ready ? $vehicle : null;
    }

    /**
     * Preventive plans for the vans and the most sensitive categories, plus their past interventions.
     */
    private function seedMaintenancePlans(): void
    {
        $actor = $this->member('sophie.keller@example.com');
        $today = now($this->station->timezone)->startOfDay();
        $plans = [];
        $obVan = $this->station->vehicles()->where('plate', self::OB_VAN_PLATE)->whereNull('archived_at')->first();
        $engVan = $this->station->vehicles()->where('plate', self::ENG_VAN_PLATE)->whereNull('archived_at')->first();
        $liveU = $this->station->equipmentItems()->where('asset_tag', 'ENG2-001')->first();

        foreach ([[$obVan, 75, 10, 120], [$engVan, 200, -5, 118]] as [$vehicle, $serviceInDays, $inspectionInDays, $tyresInDays]) {
            if (! $vehicle instanceof Vehicle) {
                continue;
            }

            $isObVan = $vehicle->plate === self::OB_VAN_PLATE;
            $plans[] = [
                'equipment_item_id' => $vehicle->equipment_item_id,
                'name' => 'Service constructeur (20 000 km / 12 mois)',
                'interval_months' => 12,
                'interval_km' => 20000,
                'lead_days' => 30,
                'next_due_on' => $today->copy()->addDays($serviceInDays)->toDateString(),
                'next_due_km' => $isObVan ? (int) ceil(($vehicle->odometer_km + 300) / 100) * 100 : 155000,
                'notes' => 'Huiles, filtres, freins et contrôle du groupe électrogène au garage utilitaires partenaire de Schlieren.',
                'history' => $isObVan ? ['days_ago' => 290, 'cost' => 1840, 'vendor' => 'Garage utilitaires partenaire, Schlieren', 'notes' => 'Service 20 000 km effectué : huiles, filtres et plaquettes avant remplacés.'] : null,
            ];
            $plans[] = [
                'equipment_item_id' => $vehicle->equipment_item_id,
                'name' => 'Expertise MFK (contrôle technique annuel)',
                'interval_months' => 12,
                'interval_km' => null,
                'lead_days' => 30,
                'next_due_on' => $today->copy()->addDays($inspectionInDays)->toDateString(),
                'next_due_km' => null,
                'notes' => 'Rendez-vous au service cantonal des automobiles ; prévoir le véhicule vide et le permis de circulation.',
                'history' => null,
            ];
            $plans[] = [
                'equipment_item_id' => $vehicle->equipment_item_id,
                'name' => 'Changement saisonnier des pneus (été / hiver)',
                'interval_months' => 6,
                'interval_km' => null,
                'lead_days' => 21,
                'next_due_on' => $today->copy()->addDays($tyresInDays)->toDateString(),
                'next_due_km' => null,
                'notes' => 'Pneus stockés chez le garage partenaire. Contrôler la profondeur des sculptures (minimum 4 mm en hiver).',
                'history' => null,
            ];
        }

        $plans[] = [
            'equipment_category_id' => $this->categories->get('Caméras')?->id,
            'name' => 'Nettoyage du capteur et contrôle du back-focus',
            'interval_months' => 6,
            'interval_km' => null,
            'lead_days' => 14,
            'next_due_on' => $today->copy()->addDays(6)->toDateString(),
            'next_due_km' => null,
            'notes' => 'Nettoyage en salle propre, mise à jour du firmware et contrôle du back-focus sur mire.',
            'history' => null,
        ];
        $plans[] = [
            'equipment_category_id' => $this->categories->get('Alimentation')?->id,
            'name' => 'Contrôle de sécurité électrique (OIBT / test PAT)',
            'interval_months' => 12,
            'interval_km' => null,
            'lead_days' => 30,
            'next_due_on' => $today->copy()->addDays(60)->toDateString(),
            'next_due_km' => null,
            'notes' => 'Mesure d’isolement et de continuité du conducteur de protection ; étiquette de contrôle datée sur chaque appareil.',
            'history' => ['days_ago' => 305, 'cost' => 180, 'vendor' => 'Partenaire technique Zurich', 'notes' => 'Test PAT réussi, étiquette de contrôle apposée.', 'items' => 2],
        ];

        if ($liveU !== null) {
            $plans[] = [
                'equipment_item_id' => $liveU->id,
                'name' => 'Mise à jour du firmware et test de transmission LiveU',
                'interval_months' => 3,
                'interval_km' => null,
                'lead_days' => 7,
                'next_due_on' => $today->copy()->addDays(3)->toDateString(),
                'next_due_km' => null,
                'notes' => 'Installer le dernier firmware, vérifier les cartes SIM des quatre opérateurs et faire un direct test vers la régie.',
                'history' => null,
            ];
        }

        foreach ($plans as $plan) {
            if (($plan['equipment_item_id'] ?? null) === null && ($plan['equipment_category_id'] ?? null) === null) {
                continue;
            }

            $history = $plan['history'];
            $saved = app(SaveMaintenancePlan::class)->handle($this->station, $actor, [
                'equipment_item_id' => $plan['equipment_item_id'] ?? null,
                'equipment_category_id' => $plan['equipment_category_id'] ?? null,
                'name' => $plan['name'],
                'interval_months' => $plan['interval_months'],
                'interval_km' => $plan['interval_km'],
                'lead_days' => $plan['lead_days'],
                'next_due_on' => $plan['next_due_on'],
                'next_due_km' => $plan['next_due_km'],
                'notes' => $plan['notes'],
                'is_active' => true,
            ]);

            if ($history !== null) {
                $this->recordPreventiveHistory($saved, $actor, $today->copy()->subDays($history['days_ago']), $history['cost'], $history['vendor'], $history['notes'], $history['items'] ?? 1);
            }
        }
    }

    /**
     * A preventive intervention carried out in the past: resolved work orders and the plan's last done date.
     */
    private function recordPreventiveHistory(MaintenancePlan $plan, User $actor, CarbonInterface $doneOn, int $costChf, string $vendor, string $notes, int $itemCount): void
    {
        $items = $plan->equipment_item_id !== null
            ? $this->station->equipmentItems()->whereKey($plan->equipment_item_id)->get()
            : $this->station->equipmentItems()
                ->where('equipment_category_id', $plan->equipment_category_id)
                ->where('lifecycle_status', EquipmentLifecycleStatus::Active)
                ->where('serial_number', 'like', 'DEMO-%')
                ->orderBy('asset_tag')
                ->limit($itemCount)
                ->get();
        $openedAt = $doneOn->copy()->subDays(2)->addHours(9);
        $resolvedAt = $doneOn->copy()->addHours(15);

        foreach ($items as $item) {
            $state = $this->equipmentState($item);
            $issue = EquipmentIssue::create([
                'station_id' => $this->station->id,
                'equipment_item_id' => $item->id,
                'maintenance_plan_id' => $plan->id,
                'type' => EquipmentIssueType::Preventive,
                'status' => EquipmentIssueStatus::Resolved,
                'description' => $plan->name,
                'opened_at' => $openedAt,
                'scheduled_for' => $doneOn->toDateString(),
                'vendor' => $vendor,
                'cost_cents' => $costChf * 100,
                'resolved_by_id' => $actor->id,
                'resolved_at' => $resolvedAt,
                'resolution_notes' => $notes,
            ]);
            $this->ledger->handle(
                $this->station,
                null,
                LedgerEventType::IssueOpened,
                "Entretien préventif à prévoir : {$plan->name}",
                [['equipment_item_id' => $item->id, 'before' => $state, 'after' => $state]],
                ['payload' => ['description' => $issue->description, 'issue_type' => EquipmentIssueType::Preventive->value, 'plan_id' => $plan->id], 'occurred_at' => $openedAt],
            );
            $this->ledger->handle(
                $this->station,
                $actor,
                LedgerEventType::IssueResolved,
                "Incident résolu pour {$item->asset_tag}",
                [['equipment_item_id' => $item->id, 'before' => $state, 'after' => $state]],
                ['payload' => ['resolution_notes' => $notes], 'occurred_at' => $resolvedAt],
            );
        }

        $plan->update(['last_done_on' => $doneOn->toDateString()]);
    }

    /**
     * Run a callback as if it happened at the given moment (dates of records and ledger entries).
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    private function at(CarbonInterface $moment, Closure $callback): mixed
    {
        $previous = Carbon::getTestNow();
        Carbon::setTestNow($moment);

        try {
            return $callback();
        } finally {
            Carbon::setTestNow($previous);
        }
    }

    /**
     * Pool equipment free to travel as extra load: in service, in the store, in no kit and not booked in the period.
     *
     * @param  list<string>  $excluded
     * @return Collection<int, EquipmentItem>
     */
    private function spareItems(string $category, int $count, CarbonInterface $from, CarbonInterface $until, array $excluded = [], ?string $model = null): Collection
    {
        $categoryId = $this->categories->get($category)?->id;

        if ($categoryId === null || $count < 1) {
            return collect();
        }

        return $this->station->equipmentItems()
            ->where('equipment_category_id', $categoryId)
            ->when($model !== null, fn (Builder $query) => $query->where('model', $model))
            ->where('lifecycle_status', EquipmentLifecycleStatus::Active)
            ->where('custody_status', EquipmentCustodyStatus::Available)
            ->whereIn('condition', [EquipmentCondition::Good, EquipmentCondition::Worn])
            ->whereNotIn('id', $excluded)
            ->whereDoesntHave('kits')
            ->whereDoesntHave('vehicle')
            ->whereDoesntHave('reservationItems', fn (Builder $query) => $query->whereHas('reservation', fn (Builder $query) => $query
                ->whereIn('status', self::BOOKED_STATUSES)
                ->where('starts_at', '<', $until)
                ->where('ends_at', '>', $from)))
            ->orderBy('asset_tag')
            ->limit($count)
            ->get();
    }

    /**
     * Where an item goes back after a booking: a fitted item stays in its van, a chassis keeps its place,
     * pool equipment returns to the store of its category.
     */
    private function homeLocation(EquipmentItem $equipment): ?Location
    {
        if ($equipment->vehicle()->exists()) {
            return $equipment->currentLocation;
        }

        $loadout = $equipment->kits()->where('is_indivisible', true)->first();

        if ($loadout !== null) {
            return $loadout->homeLocation;
        }

        return $this->categoryHome($equipment->category?->name);
    }

    private function categoryHome(?string $category): ?Location
    {
        return $this->locations->get(self::CATEGORY_HOMES[$category ?? ''] ?? self::DEFAULT_HOME);
    }

    /**
     * The odometer reading to record on a report line: only the chassis of a van carries one.
     */
    private function odometerReading(EquipmentItem $equipment, ?int $odometerKm): ?int
    {
        if ($odometerKm === null || ! $equipment->vehicle()->exists()) {
            return null;
        }

        app(VehicleOdometer::class)->record($equipment, $odometerKm);

        return $odometerKm;
    }

    private function member(string $email): User
    {
        return $this->users->first(fn (User $user): bool => $user->email === $email) ?? $this->owner;
    }

    private function recordApproval(Reservation $reservation, CarbonInterface $occurredAt): void
    {
        $this->recordEquipmentEvent(
            $reservation,
            LedgerEventType::ReservationApproved,
            "Réservation approuvée : {$reservation->title}",
            $this->ledgerItems($reservation),
            $occurredAt,
        );
    }

    /**
     * @param  array<int, array{equipment_item_id: string, before?: array<string, mixed>|null, after?: array<string, mixed>|null}>  $items
     * @param  array<string, mixed>  $payload
     */
    private function recordEquipmentEvent(
        Reservation $reservation,
        LedgerEventType $eventType,
        string $summary,
        array $items,
        CarbonInterface $occurredAt,
        array $payload = [],
        ?User $actor = null,
    ): void {
        $this->ledger->handle(
            $this->station,
            $actor ?? $this->owner,
            $eventType,
            $summary,
            $items,
            ['reservation_id' => $reservation->id, 'payload' => $payload, 'occurred_at' => $occurredAt],
        );
    }

    /** @return array<int, array{equipment_item_id: string}> */
    private function ledgerItems(Reservation $reservation): array
    {
        return $reservation->items->map(fn (ReservationItem $item): array => ['equipment_item_id' => $item->equipment_item_id])->all();
    }

    private function conditionReport(
        ReservationItem $reservationItem,
        ConditionReportPhase $phase,
        EquipmentCondition $condition,
        CarbonInterface $reportedAt,
        string $notes,
        ?Location $location = null,
        ?int $odometerKm = null,
    ): ConditionReport {
        return ConditionReport::create([
            'station_id' => $this->station->id,
            'reservation_id' => $reservationItem->reservation_id,
            'reservation_item_id' => $reservationItem->id,
            'equipment_item_id' => $reservationItem->equipment_item_id,
            'actor_user_id' => $this->owner->id,
            'location_id' => $location->id ?? $reservationItem->equipmentItem->current_location_id,
            'phase' => $phase,
            'condition' => $condition,
            'disposition' => $phase === ConditionReportPhase::ReturnAccepted ? EquipmentLifecycleStatus::Active : null,
            'notes' => $notes,
            'odometer_km' => $odometerKm,
            'reported_at' => $reportedAt,
        ]);
    }

    private function createIssue(EquipmentItem $equipment, EquipmentIssueType $type, string $description, CarbonInterface $openedAt): EquipmentIssue
    {
        return EquipmentIssue::create([
            'station_id' => $this->station->id,
            'equipment_item_id' => $equipment->id,
            'opened_by_id' => $this->owner->id,
            'type' => $type,
            'status' => EquipmentIssueStatus::Open,
            'description' => $description,
            'opened_at' => $openedAt,
        ]);
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function recordIssueOpened(EquipmentIssue $issue, array $before, array $after, CarbonInterface $occurredAt): void
    {
        $this->ledger->handle(
            $this->station,
            $this->owner,
            LedgerEventType::IssueOpened,
            "Incident ouvert pour {$issue->equipmentItem->asset_tag}",
            [['equipment_item_id' => $issue->equipment_item_id, 'before' => $before, 'after' => $after]],
            ['payload' => ['description' => $issue->description, 'issue_type' => $issue->type->value], 'occurred_at' => $occurredAt],
        );
    }

    /**
     * @param  Collection<int, int>  $usedEquipment
     * @param  array<string, int>  $categoryCounts
     * @return Collection<int, EquipmentItem>
     */
    private function takeUnusedEquipment(Collection $usedEquipment, array $categoryCounts): Collection
    {
        $selected = collect();

        foreach ($categoryCounts as $category => $count) {
            $items = $this->equipment
                ->filter(fn (EquipmentItem $item): bool => ! $usedEquipment->contains($item->id) && $item->category?->name === $category)
                ->take($count);
            $selected->push(...$items);
            $usedEquipment->push(...$items->pluck('id'));
        }

        return $selected->values();
    }

    /** @return array<string, array{id: string, name: string}|null> */
    private function reservationSelection(int $index, int $count): array
    {
        if ($index % 5 === 0) {
            $kit = $this->kits->get($index % $this->kits->count());

            if ($kit !== null) {
                return $kit->equipmentItems->mapWithKeys(fn (EquipmentItem $item): array => [
                    $item->id => ['id' => $kit->id, 'name' => $kit->name],
                ])->all();
            }
        }

        $equipmentCount = $this->equipment->count();

        return collect(range(0, $count - 1))->mapWithKeys(function (int $offset) use ($index, $equipmentCount): array {
            $item = $this->equipment->get((($index * 7) + $offset) % $equipmentCount);

            return $item === null ? [] : [$item->id => null];
        })->all();
    }

    /** @return array<string, mixed> */
    private function equipmentState(EquipmentItem $equipment): array
    {
        return $equipment->only([
            'asset_tag', 'name', 'equipment_category_id', 'current_location_id', 'condition',
            'lifecycle_status', 'custody_status', 'retired_at',
        ]);
    }

    private function verifiedUser(string $name, string $email): User
    {
        $user = User::query()->firstOrCreate(
            ['email' => $email],
            ['name' => $name, 'password' => 'password'],
        );

        if ($user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return $user;
    }

    private function activateForOwner(): void
    {
        $this->station->users()->syncWithoutDetaching([$this->owner->id => [
            'role' => 'manager',
            'can_auto_approve' => true,
            'can_self_service' => true,
        ]]);
        $this->owner->update(['current_station_id' => $this->station->id]);
    }

    /**
     * Productions keyed by a short handle, with day offsets from today.
     *
     * @return array<string, array{created_by: string, code: string, name: string, client: string, status: ProductionStatus, starts: int, ends: int, location_name: string, location_address: string, lead: string, notes: string, crew: array<string, string>}>
     */
    private function productionBlueprints(): array
    {
        return [
            'hockey' => [
                'created_by' => 'marco.rossi@example.com', 'code' => 'SPORT-HCD-ZSC', 'name' => 'Hockey National League – HCD vs ZSC',
                'client' => 'Rédaction des sports', 'status' => ProductionStatus::Confirmed, 'starts' => -1, 'ends' => 1,
                'location_name' => 'Patinoire de Davos', 'location_address' => 'Talstrasse 41, 7270 Davos Platz', 'lead' => 'marco.rossi@example.com',
                'notes' => 'Retransmission en direct : trois caméras système, ralenti et commentaire sur place. Montage du car la veille, répétition à 18 h 30.',
                'crew' => [
                    'marco.rossi@example.com' => 'Chef d’équipe technique', 'maya.fernandes@example.com' => 'Réalisatrice', 'jonas.frei@example.com' => 'Ingénieur vision',
                    'nadia.benali@example.com' => 'Preneuse de son', 'pierre.dubois@example.com' => 'Cadreur', 'david.nguyen@example.com' => 'Opérateur ralenti',
                ],
            ],
            'magazine' => [
                'created_by' => 'sophie.keller@example.com', 'code' => 'MAG-REGARDS', 'name' => 'Regards d’ici – magazine hebdomadaire',
                'client' => 'Rédaction magazine', 'status' => ProductionStatus::Confirmed, 'starts' => -120, 'ends' => 90,
                'location_name' => 'Studio A et tournages régionaux', 'location_address' => 'Bâtiment des studios', 'lead' => 'sophie.keller@example.com',
                'notes' => 'Magazine de 26 minutes diffusé le jeudi. Tournages du lundi au mercredi, enregistrement du plateau le jeudi matin.',
                'crew' => [
                    'sophie.keller@example.com' => 'Productrice', 'maya.fernandes@example.com' => 'Journaliste reporter d’images (JRI)',
                    'lea.meier@example.com' => 'Preneuse de son', 'david.nguyen@example.com' => 'Monteur',
                ],
            ],
            'news' => [
                'created_by' => 'sophie.keller@example.com', 'code' => 'NEWS-JDS', 'name' => 'Journal du soir',
                'client' => 'Rédaction de l’actualité', 'status' => ProductionStatus::Confirmed, 'starts' => -200, 'ends' => 165,
                'location_name' => 'Studio A', 'location_address' => 'Bâtiment des studios', 'lead' => 'sophie.keller@example.com',
                'notes' => 'Édition quotidienne de 19 h 30. Le véhicule ENG 2 assure les directs régionaux ; matériel rendu le soir même.',
                'crew' => [
                    'sophie.keller@example.com' => 'Rédactrice en chef adjointe', 'pierre.dubois@example.com' => 'Journaliste reporter d’images (JRI)',
                    'nadia.benali@example.com' => 'Preneuse de son', 'jonas.frei@example.com' => 'Technicien d’exploitation', 'david.nguyen@example.com' => 'Monteur',
                ],
            ],
            'election' => [
                'created_by' => 'sophie.keller@example.com', 'code' => 'ELEC-FED', 'name' => 'Soirée électorale fédérale',
                'client' => 'Rédaction politique', 'status' => ProductionStatus::Planned, 'starts' => 18, 'ends' => 19,
                'location_name' => 'Palais fédéral, Berne', 'location_address' => 'Bundesplatz 3, 3005 Berne', 'lead' => 'marco.rossi@example.com',
                'notes' => 'Plateau extérieur et duplex avec le studio de 12 h à 2 h. Accréditations à demander à la Chancellerie fédérale.',
                'crew' => [
                    'marco.rossi@example.com' => 'Chef d’équipe technique', 'sophie.keller@example.com' => 'Productrice', 'maya.fernandes@example.com' => 'Réalisatrice',
                    'jonas.frei@example.com' => 'Ingénieur vision', 'nadia.benali@example.com' => 'Preneuse de son', 'pierre.dubois@example.com' => 'Cadreur',
                ],
            ],
            'documentary' => [
                'created_by' => 'sophie.keller@example.com', 'code' => 'DOC-GOTHARD', 'name' => 'Les gardiens du Gothard – documentaire',
                'client' => 'Unité documentaires', 'status' => ProductionStatus::Wrapped, 'starts' => -115, 'ends' => -60,
                'location_name' => 'Col du Gothard', 'location_address' => '6780 Airolo', 'lead' => 'maya.fernandes@example.com',
                'notes' => 'Documentaire de 52 minutes. Tournage terminé ; le matériel est rentré et contrôlé.',
                'crew' => [
                    'maya.fernandes@example.com' => 'Réalisatrice', 'pierre.dubois@example.com' => 'Journaliste reporter d’images (JRI)', 'lea.meier@example.com' => 'Preneuse de son',
                ],
            ],
            'concert' => [
                'created_by' => 'marco.rossi@example.com', 'code' => 'LIVE-CATHEDRALE', 'name' => 'Concert symphonique en direct – Cathédrale de Lausanne',
                'client' => 'Rédaction culture', 'status' => ProductionStatus::Wrapped, 'starts' => -24, 'ends' => -23,
                'location_name' => 'Cathédrale de Lausanne', 'location_address' => 'Place de la Cathédrale, 1005 Lausanne', 'lead' => 'marco.rossi@example.com',
                'notes' => 'Captation multicaméra en direct. Car régie stationné sur la place, tirage fibre de 250 m jusqu’à la nef.',
                'crew' => [
                    'marco.rossi@example.com' => 'Chef d’équipe technique', 'jonas.frei@example.com' => 'Ingénieur vision', 'nadia.benali@example.com' => 'Preneuse de son',
                ],
            ],
            'festival' => [
                'created_by' => 'sophie.keller@example.com', 'code' => 'CULT-LUCERNE', 'name' => 'Festival culturel de Lucerne – captation',
                'client' => 'Rédaction culture', 'status' => ProductionStatus::Cancelled, 'starts' => 38, 'ends' => 46,
                'location_name' => 'Vieille ville de Lucerne', 'location_address' => '6004 Lucerne', 'lead' => 'sophie.keller@example.com',
                'notes' => 'Annulée : l’organisateur a reporté le festival à l’année prochaine. Les réservations liées ont été annulées.',
                'crew' => [
                    'sophie.keller@example.com' => 'Productrice', 'maya.fernandes@example.com' => 'Réalisatrice', 'lea.meier@example.com' => 'Preneuse de son',
                ],
            ],
        ];
    }

    /**
     * The vans: the OB van and the reportage van reuse the seeded vehicle locations as cargo spaces.
     *
     * @return list<array{location: string, plate: string, vin: string, seats: int, payload_kg: int, license_category: string, odometer_km: int, notes: string, acquired_days_ago: int, archived: bool, chassis: array{asset_tag: string, name: string, manufacturer: string, model: string, description: string}, fitted: list<array{tag: string, category: string, name: string, manufacturer: string, model: string, description: string}>}>
     */
    private function vehicleBlueprints(): array
    {
        $controlRoom = self::CONTROL_ROOM_CATEGORY;

        return [
            [
                'location' => 'Car régie 1', 'plate' => self::OB_VAN_PLATE, 'vin' => 'WDB9066351S482613', 'seats' => 6, 'payload_kg' => 1850,
                'license_category' => 'C1', 'odometer_km' => 83460, 'acquired_days_ago' => 1650, 'archived' => false,
                'notes' => 'Car de retransmission trois caméras : régie vidéo, son et intercom installés à demeure. Hauteur 3,4 m : vérifier les accès aux sites.',
                'chassis' => [
                    'asset_tag' => 'VEH-001', 'name' => 'Car régie 1', 'manufacturer' => 'Mercedes-Benz', 'model' => 'Sprinter 519 CDI',
                    'description' => 'Car de retransmission extérieure carrossé, climatisé, avec groupe électrogène et passe-câbles.',
                ],
                'fitted' => [
                    ['tag' => 'CR1-001', 'category' => $controlRoom, 'name' => 'Mélangeur vidéo 4 M/E', 'manufacturer' => 'Blackmagic Design', 'model' => 'ATEM 4 M/E Constellation 4K', 'description' => 'Mélangeur de production installé dans la baie de régie, avec son panneau de commande.'],
                    ['tag' => 'CR1-002', 'category' => 'Caméras', 'name' => 'Caméra système 1', 'manufacturer' => 'Sony', 'model' => 'HDC-3500', 'description' => 'Chaîne caméra système reliée à sa CCU par fibre SMPTE.'],
                    ['tag' => 'CR1-003', 'category' => 'Caméras', 'name' => 'Caméra système 2', 'manufacturer' => 'Sony', 'model' => 'HDC-3500', 'description' => 'Chaîne caméra système reliée à sa CCU par fibre SMPTE.'],
                    ['tag' => 'CR1-004', 'category' => 'Caméras', 'name' => 'Caméra système 3', 'manufacturer' => 'Sony', 'model' => 'HDC-3500', 'description' => 'Chaîne caméra système reliée à sa CCU par fibre SMPTE.'],
                    ['tag' => 'CR1-005', 'category' => $controlRoom, 'name' => 'Unité de contrôle caméra 1', 'manufacturer' => 'Sony', 'model' => 'HDCU-3500', 'description' => 'CCU montée en baie, pilotée depuis le pupitre de l’ingénieur vision.'],
                    ['tag' => 'CR1-006', 'category' => $controlRoom, 'name' => 'Unité de contrôle caméra 2', 'manufacturer' => 'Sony', 'model' => 'HDCU-3500', 'description' => 'CCU montée en baie, pilotée depuis le pupitre de l’ingénieur vision.'],
                    ['tag' => 'CR1-007', 'category' => $controlRoom, 'name' => 'Unité de contrôle caméra 3', 'manufacturer' => 'Sony', 'model' => 'HDCU-3500', 'description' => 'CCU montée en baie, pilotée depuis le pupitre de l’ingénieur vision.'],
                    ['tag' => 'CR1-008', 'category' => 'Sans-fil et communications', 'name' => 'Intercom sans fil', 'manufacturer' => 'Riedel', 'model' => 'Bolero S', 'description' => 'Antennes et six postes ceinture reliés à la matrice d’intercom du car.'],
                    ['tag' => 'CR1-009', 'category' => $controlRoom, 'name' => 'Enregistreur de ralenti 1', 'manufacturer' => 'Blackmagic Design', 'model' => 'HyperDeck Extreme 8K HDR', 'description' => 'Enregistreur pour les ralentis et la sauvegarde du programme.'],
                    ['tag' => 'CR1-010', 'category' => $controlRoom, 'name' => 'Enregistreur de ralenti 2', 'manufacturer' => 'Blackmagic Design', 'model' => 'HyperDeck Extreme 8K HDR', 'description' => 'Enregistreur pour les ralentis et la sauvegarde du programme.'],
                    ['tag' => 'CR1-011', 'category' => $controlRoom, 'name' => 'Multiviewer de régie', 'manufacturer' => 'Blackmagic Design', 'model' => 'MultiView 16', 'description' => 'Affichage des sources, du préliminaire et du programme sur le mur d’écrans.'],
                    ['tag' => 'CR1-012', 'category' => 'Audio', 'name' => 'Console de mixage audio', 'manufacturer' => 'Yamaha', 'model' => 'DM7 Compact', 'description' => 'Console numérique de la cabine son, avec stagebox Dante.'],
                    ['tag' => 'CR1-013', 'category' => 'Contrôle vidéo', 'name' => 'Moniteur de forme d’onde', 'manufacturer' => 'Leader', 'model' => 'LV5600', 'description' => 'Oscilloscope et vectorscope du pupitre de l’ingénieur vision.'],
                    ['tag' => 'CR1-014', 'category' => 'Contrôle vidéo', 'name' => 'Moniteur de régie 1', 'manufacturer' => 'Sony', 'model' => 'LMD-A170', 'description' => 'Moniteur de contrôle encastré dans le mur d’écrans.'],
                    ['tag' => 'CR1-015', 'category' => 'Contrôle vidéo', 'name' => 'Moniteur de régie 2', 'manufacturer' => 'Sony', 'model' => 'LMD-A170', 'description' => 'Moniteur de contrôle encastré dans le mur d’écrans.'],
                    ['tag' => 'CR1-016', 'category' => 'Contrôle vidéo', 'name' => 'Moniteur de régie 3', 'manufacturer' => 'Sony', 'model' => 'LMD-A170', 'description' => 'Moniteur de contrôle encastré dans le mur d’écrans.'],
                    ['tag' => 'CR1-017', 'category' => 'Alimentation', 'name' => 'Onduleur de la baie technique', 'manufacturer' => 'APC', 'model' => 'Smart-UPS SRT 5000', 'description' => 'Protège la régie lors du basculement entre secteur et groupe électrogène.'],
                    ['tag' => 'CR1-018', 'category' => 'Alimentation', 'name' => 'Distribution électrique CEE 32 A', 'manufacturer' => 'PCE', 'model' => 'CEE 32A / 6×T13', 'description' => 'Coffret de distribution avec disjoncteurs différentiels pour les équipements extérieurs.'],
                    ['tag' => 'CR1-019', 'category' => $controlRoom, 'name' => 'Touret fibre SMPTE 300 m (1)', 'manufacturer' => 'Schill', 'model' => 'SMPTE 311M 300 m', 'description' => 'Touret de câble hybride fibre pour relier une caméra système au car.'],
                    ['tag' => 'CR1-020', 'category' => $controlRoom, 'name' => 'Touret fibre SMPTE 300 m (2)', 'manufacturer' => 'Schill', 'model' => 'SMPTE 311M 300 m', 'description' => 'Touret de câble hybride fibre pour relier une caméra système au car.'],
                ],
            ],
            [
                'location' => 'Véhicule ENG 2', 'plate' => self::ENG_VAN_PLATE, 'vin' => 'WV1ZZZSYZM9041177', 'seats' => 3, 'payload_kg' => 1100,
                'license_category' => 'B', 'odometer_km' => 141830, 'acquired_days_ago' => 1280, 'archived' => false,
                'notes' => 'Véhicule de reportage quatre roues motrices avec transmission en direct par réseaux cellulaires.',
                'chassis' => [
                    'asset_tag' => 'VEH-002', 'name' => 'Véhicule ENG 2', 'manufacturer' => 'Volkswagen', 'model' => 'Crafter 35 TDI 4MOTION',
                    'description' => 'Fourgon de reportage aménagé : rangements calés, convertisseur et mât d’antennes.',
                ],
                'fitted' => [
                    ['tag' => 'ENG2-001', 'category' => 'Sans-fil et communications', 'name' => 'Unité de transmission LiveU', 'manufacturer' => 'LiveU', 'model' => 'LU800', 'description' => 'Transmission en direct par agrégation de quatre réseaux cellulaires, antennes sur le toit.'],
                    ['tag' => 'ENG2-002', 'category' => 'Caméras', 'name' => 'Caméra ENG du véhicule', 'manufacturer' => 'Sony', 'model' => 'PXW-Z280', 'description' => 'Caméra de reportage rangée dans son berceau, prête à tourner avec batteries en charge.'],
                    ['tag' => 'ENG2-003', 'category' => 'Machinerie', 'name' => 'Trépied du véhicule', 'manufacturer' => 'Sachtler', 'model' => 'Flowtech 75', 'description' => 'Trépied fixé dans la porte latérale.'],
                    ['tag' => 'ENG2-004', 'category' => 'Éclairage', 'name' => 'Valise de tubes LED', 'manufacturer' => 'Astera', 'model' => 'Titan Tube', 'description' => 'Valise de tubes LED sans fil pour les directs de nuit.'],
                    ['tag' => 'ENG2-005', 'category' => 'Alimentation', 'name' => 'Convertisseur 12 V / 230 V', 'manufacturer' => 'Victron Energy', 'model' => 'Phoenix Inverter 12/1200', 'description' => 'Alimente la LiveU et les chargeurs sur la batterie auxiliaire du véhicule.'],
                    ['tag' => 'ENG2-006', 'category' => 'Audio', 'name' => 'Micro HF du reporter', 'manufacturer' => 'Sennheiser', 'model' => 'EW-DP ME2', 'description' => 'Micro-cravate sans fil réservé aux directs du véhicule.'],
                ],
            ],
            [
                'location' => 'Ancien véhicule ENG 1', 'plate' => 'ZH 189044', 'vin' => 'ZCFC35A0005912284', 'seats' => 3, 'payload_kg' => 1250,
                'license_category' => 'B', 'odometer_km' => 268400, 'acquired_days_ago' => 3400, 'archived' => true,
                'notes' => 'Ancien véhicule de reportage, remplacé par le Véhicule ENG 2 et vendu.',
                'chassis' => [
                    'asset_tag' => 'VEH-003', 'name' => 'Ancien véhicule ENG 1', 'manufacturer' => 'Iveco', 'model' => 'Daily 35S16',
                    'description' => 'Fourgon de reportage de première génération.',
                ],
                'fitted' => [],
            ],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function equipmentBlueprints(): array
    {
        return [
            ['prefix' => 'CAM', 'category' => 'Caméras', 'location' => 'Réserve des caméras', 'count' => 12, 'description' => 'Boîtier de caméra de diffusion ou de cinéma avec ses accessoires de base attribués.', 'variants' => [
                ['manufacturer' => 'Sony', 'model' => 'FX6', 'label' => 'Caméra cinéma'],
                ['manufacturer' => 'Sony', 'model' => 'PXW-Z280', 'label' => 'Caméra ENG'],
                ['manufacturer' => 'Canon', 'model' => 'C300 Mark III', 'label' => 'Caméra cinéma'],
                ['manufacturer' => 'Sony', 'model' => 'A7S III', 'label' => 'Caméra compacte'],
            ]],
            ['prefix' => 'LEN', 'category' => 'Objectifs', 'location' => 'Réserve des caméras', 'count' => 14, 'description' => 'Objectif suivi individuellement avec bouchons, pare-soleil et étui adapté.', 'variants' => [
                ['manufacturer' => 'Canon', 'model' => 'CN7x17 KAS S', 'label' => 'Zoom broadcast'],
                ['manufacturer' => 'Sony', 'model' => 'FE 24-70mm F2.8 GM II', 'label' => 'Zoom standard'],
                ['manufacturer' => 'Canon', 'model' => 'CN-E 18-80mm', 'label' => 'Zoom cinéma compact'],
                ['manufacturer' => 'Sigma', 'model' => '14-24mm F2.8 DG DN', 'label' => 'Zoom grand-angle'],
            ]],
            ['prefix' => 'AUD', 'category' => 'Audio', 'location' => 'Réserve audio', 'count' => 18, 'description' => 'Matériel audio de production fourni avec des câbles étiquetés ou un support attribué.', 'variants' => [
                ['manufacturer' => 'Sennheiser', 'model' => 'EW-DP ME2', 'label' => 'Micro-cravate sans fil'],
                ['manufacturer' => 'Sennheiser', 'model' => 'MKH 416', 'label' => 'Microphone canon'],
                ['manufacturer' => 'Sound Devices', 'model' => 'MixPre-6 II', 'label' => 'Enregistreur de terrain'],
                ['manufacturer' => 'Rode', 'model' => 'NTG5', 'label' => 'Microphone canon'],
            ]],
            ['prefix' => 'LGT', 'category' => 'Éclairage', 'location' => 'Zone éclairage', 'count' => 16, 'description' => 'Projecteur LED de production avec câble d’alimentation, câble de sécurité et protection de transport.', 'variants' => [
                ['manufacturer' => 'Aputure', 'model' => 'LS 600d Pro', 'label' => 'Projecteur LED lumière du jour'],
                ['manufacturer' => 'ARRI', 'model' => 'SkyPanel S60-C', 'label' => 'Éclairage doux RGBW'],
                ['manufacturer' => 'Aputure', 'model' => 'Nova P300c', 'label' => 'Panneau RGBWW'],
                ['manufacturer' => 'Astera', 'model' => 'Titan Tube', 'label' => 'Tube LED sans fil'],
            ]],
            ['prefix' => 'GRP', 'category' => 'Machinerie', 'location' => 'Zone éclairage', 'count' => 12, 'description' => 'Matériel de machinerie étiqueté individuellement pour le rapprochement des kits et l’inspection de sécurité.', 'variants' => [
                ['manufacturer' => 'Manfrotto', 'model' => '1004BAC', 'label' => 'Pied d’éclairage principal'],
                ['manufacturer' => 'Avenger', 'model' => 'A2030D', 'label' => 'Pied en C'],
                ['manufacturer' => 'Sachtler', 'model' => 'Flowtech 75', 'label' => 'Système de trépied'],
            ]],
            ['prefix' => 'MON', 'category' => 'Contrôle vidéo', 'location' => 'Local principal du matériel', 'count' => 8, 'description' => 'Moniteur sur caméra ou de terrain avec alimentation et pare-soleil attribués.', 'variants' => [
                ['manufacturer' => 'SmallHD', 'model' => 'Cine 7', 'label' => 'Moniteur de terrain'],
                ['manufacturer' => 'Atomos', 'model' => 'Ninja Ultra', 'label' => 'Moniteur-enregistreur'],
                ['manufacturer' => 'Sony', 'model' => 'LMD-A170', 'label' => 'Moniteur de production'],
            ]],
            ['prefix' => 'PWR', 'category' => 'Alimentation', 'location' => 'Local principal du matériel', 'count' => 10, 'description' => 'Batterie de production haute capacité ou accessoire d’alimentation géré.', 'variants' => [
                ['manufacturer' => 'Core SWX', 'model' => 'Helix Max 150', 'label' => 'Batterie V-Mount'],
                ['manufacturer' => 'Bebob', 'model' => 'V150MICRO', 'label' => 'Batterie V-Mount'],
                ['manufacturer' => 'Hawk-Woods', 'model' => 'VL-M150D', 'label' => 'Chargeur double'],
            ]],
            ['prefix' => 'COM', 'category' => 'Sans-fil et communications', 'location' => 'Local principal du matériel', 'count' => 8, 'description' => 'Matériel de vidéo sans fil, d’intercom ou de communication d’équipe.', 'variants' => [
                ['manufacturer' => 'Hollyland', 'model' => 'Solidcom C1 Pro', 'label' => 'Intercom sans fil'],
                ['manufacturer' => 'Teradek', 'model' => 'Bolt 6 LT', 'label' => 'Liaison vidéo sans fil'],
                ['manufacturer' => 'Motorola', 'model' => 'R7', 'label' => 'Radio de production'],
            ]],
            ['prefix' => 'MED', 'category' => 'Médias et stockage', 'location' => 'Local principal du matériel', 'count' => 10, 'description' => 'Support d’enregistrement ou matériel de gestion des données de terrain suivi individuellement.', 'variants' => [
                ['manufacturer' => 'Sony', 'model' => 'CEA-G160T', 'label' => 'Carte CFexpress'],
                ['manufacturer' => 'SanDisk Professional', 'model' => 'PRO-G40 4TB', 'label' => 'SSD de terrain'],
                ['manufacturer' => 'Angelbird', 'model' => 'AV PRO CFexpress 1TB', 'label' => 'Carte CFexpress'],
            ]],
            ['prefix' => 'ACC', 'category' => 'Accessoires', 'location' => 'Local principal du matériel', 'count' => 8, 'description' => 'Accessoire de production suivi individuellement avec une position de stockage définie.', 'variants' => [
                ['manufacturer' => 'Tilta', 'model' => 'Nucleus-M', 'label' => 'Follow focus sans fil'],
                ['manufacturer' => 'Tentacle Sync', 'model' => 'Sync E mkII', 'label' => 'Boîtier timecode'],
                ['manufacturer' => 'Ambient', 'model' => 'QS Mini', 'label' => 'Perche audio'],
            ]],
        ];
    }
}
