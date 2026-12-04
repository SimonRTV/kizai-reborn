<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\StationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string $timezone
 * @property string $currency
 * @property bool $self_return_requires_inspection
 * @property int $ledger_sequence
 * @property CarbonInterface|null $archived_at
 * @property-read Collection<int, User> $users
 * @property-read Collection<int, StationInvitation> $invitations
 * @property-read Collection<int, Location> $locations
 * @property-read Collection<int, EquipmentCategory> $equipmentCategories
 * @property-read Collection<int, EquipmentItem> $equipmentItems
 * @property-read Collection<int, Kit> $kits
 * @property-read Collection<int, Reservation> $reservations
 * @property-read Collection<int, InventoryAudit> $inventoryAudits
 * @property-read Collection<int, LedgerEntry> $ledgerEntries
 * @property-read Collection<int, EquipmentIssue> $equipmentIssues
 * @property-read Collection<int, Production> $productions
 * @property-read Collection<int, Vehicle> $vehicles
 * @property-read Collection<int, MaintenancePlan> $maintenancePlans
 */
#[Fillable(['name', 'slug', 'timezone', 'currency', 'self_return_requires_inspection', 'ledger_sequence', 'archived_at'])]
class Station extends Model
{
    /** @use HasFactory<StationFactory> */
    use HasFactory;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['currency' => 'CHF'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'self_return_requires_inspection' => 'boolean',
            'ledger_sequence' => 'integer',
            'archived_at' => 'datetime',
        ];
    }

    /** @return BelongsToMany<User, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->withPivot(['role', 'can_auto_approve', 'can_self_service'])
            ->withTimestamps();
    }

    /** @return HasMany<StationInvitation, $this> */
    public function invitations(): HasMany
    {
        return $this->hasMany(StationInvitation::class);
    }

    /** @return HasMany<Location, $this> */
    public function locations(): HasMany
    {
        return $this->hasMany(Location::class);
    }

    /** @return HasMany<EquipmentCategory, $this> */
    public function equipmentCategories(): HasMany
    {
        return $this->hasMany(EquipmentCategory::class);
    }

    /** @return HasMany<EquipmentItem, $this> */
    public function equipmentItems(): HasMany
    {
        return $this->hasMany(EquipmentItem::class);
    }

    /** @return HasMany<Kit, $this> */
    public function kits(): HasMany
    {
        return $this->hasMany(Kit::class);
    }

    /** @return HasMany<Reservation, $this> */
    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    /** @return HasMany<InventoryAudit, $this> */
    public function inventoryAudits(): HasMany
    {
        return $this->hasMany(InventoryAudit::class);
    }

    /** @return HasMany<LedgerEntry, $this> */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }

    /** @return HasMany<EquipmentIssue, $this> */
    public function equipmentIssues(): HasMany
    {
        return $this->hasMany(EquipmentIssue::class);
    }

    /** @return HasMany<Production, $this> */
    public function productions(): HasMany
    {
        return $this->hasMany(Production::class);
    }

    /** @return HasMany<Vehicle, $this> */
    public function vehicles(): HasMany
    {
        return $this->hasMany(Vehicle::class);
    }

    /** @return HasMany<MaintenancePlan, $this> */
    public function maintenancePlans(): HasMany
    {
        return $this->hasMany(MaintenancePlan::class);
    }
}
