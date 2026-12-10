<?php

namespace App\Actions\Equipment;

use App\Actions\Imports\ImportResource;
use App\Enums\EquipmentCondition;
use App\Enums\LocationType;
use App\Http\Requests\Catalog\StoreEquipmentItemRequest;
use App\Models\EquipmentCategory;
use App\Models\EquipmentItem;
use App\Models\Location;
use App\Models\Station;
use App\Models\User;
use App\Policies\EquipmentItemPolicy;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

/**
 * CSV import of the equipment catalogue of the actor's current station.
 *
 * An item is identified by its asset tag within the station. Categories and locations are matched
 * by name and created when missing if the actor may manage them. Every row is applied through
 * SaveEquipmentItem, so each creation and update gets its ledger entry.
 */
class ImportEquipment extends ImportResource
{
    public const FIELDS = [
        'asset_tag' => 'Identifiant',
        'name' => 'Nom',
        'category' => 'Catégorie',
        'location' => 'Emplacement',
        'manufacturer' => 'Fabricant',
        'model' => 'Modèle',
        'serial_number' => 'Numéro de série',
        'acquired_on' => 'Date d’acquisition',
        'condition' => 'État',
        'description' => 'Description',
        'purchase_price' => 'Prix d’achat',
        'replacement_value' => 'Valeur de remplacement',
        'warranty_until' => 'Fin de garantie',
        'supplier' => 'Fournisseur',
        'invoice_reference' => 'Référence de facture',
    ];

    /** Plain text columns copied as they are (an empty cell clears the value). */
    private const TEXT_FIELDS = ['manufacturer', 'model', 'serial_number', 'description', 'supplier', 'invoice_reference'];

    private const DATE_FIELDS = ['acquired_on', 'warranty_until'];

    /**
     * Categories and locations of the station, loaded once per import run.
     *
     * @var array<string, Collection<int, EquipmentCategory>|Collection<int, Location>>
     */
    private array $references = [];

    public function __construct(private SaveEquipmentItem $save) {}

    public function definition(): array
    {
        return [
            'key' => 'equipment',
            'label' => 'Matériel',
            'fields' => self::FIELDS,
            'required' => ['asset_tag', 'name'],
            'columns' => ['Identifiant', 'Nom', 'Catégorie', 'Emplacement', 'État'],
            'model' => EquipmentItem::class,
            'updatePermission' => EquipmentItemPolicy::MANAGE,
            'feature' => null,
            'indexRoute' => 'equipment.index',
            'templateRoute' => 'equipment.import-template',
            'help' => 'Identifiant et nom sont obligatoires. L’identifiant d’actif repère les doublons dans la station active. '
                .'Catégories et emplacements sont reconnus par leur nom et créés s’ils n’existent pas. '
                .'États : Bon, Usé mais utilisable, Endommagé mais utilisable (Bon par défaut). '
                .'Dates au format AAAA-MM-JJ ou JJ.MM.AAAA ; montants dans la devise de la station (1234.50). '
                .'Une colonne non associée laisse la valeur existante inchangée ; une cellule vide l’efface. '
                .'Le cycle de vie, la garde et les photos ne sont pas importés.',
        ];
    }

    public function prepare(array $mapped, bool $lock, string $mode): array
    {
        [$actor, $station] = $this->context();
        $assetTag = $mapped['asset_tag'] ?? '';
        // Tags are matched regardless of case ("cam-001" updates "CAM-001"), the exact spelling first.
        $query = EquipmentItem::query()
            ->with(['category:id,name', 'currentLocation:id,name'])
            ->where('station_id', $station->id)
            ->whereRaw('lower(asset_tag) = lower(?)', [$assetTag])
            ->orderByRaw('case when asset_tag = ? then 0 else 1 end', [$assetTag]);
        $existing = $assetTag === '' ? null : ($lock ? $query->lockForUpdate() : $query)->first();
        $assetTag = $existing->asset_tag ?? $assetTag;
        $errors = [];

        $attributes = [
            'equipment_item_id' => $existing?->id,
            'asset_tag' => $assetTag,
            'name' => $mapped['name'] ?? ($existing->name ?? ''),
        ];

        foreach (self::TEXT_FIELDS as $field) {
            $attributes[$field] = array_key_exists($field, $mapped)
                ? ($mapped[$field] === '' ? null : $mapped[$field])
                : $existing?->getAttribute($field);
        }

        foreach (self::DATE_FIELDS as $field) {
            $current = $existing?->getAttribute($field);
            $attributes[$field] = $current instanceof DateTimeInterface ? $current->format('Y-m-d') : null;

            if (array_key_exists($field, $mapped)) {
                $attributes[$field] = $mapped[$field] === '' ? null : $this->parseDate($mapped[$field]);

                if ($mapped[$field] !== '' && $attributes[$field] === null) {
                    $errors[] = self::FIELDS[$field].' invalide : utilisez AAAA-MM-JJ ou JJ.MM.AAAA.';
                }
            }
        }

        foreach (StoreEquipmentItemRequest::MONEY_FIELDS as $field => $column) {
            $cents = $existing?->getAttribute($column);
            $attributes[$field] = array_key_exists($field, $mapped)
                ? StoreEquipmentItemRequest::normalizeAmount($mapped[$field])
                : (is_int($cents) ? number_format($cents / 100, 2, '.', '') : null);
        }

        $condition = $existing->condition ?? EquipmentCondition::Good;

        if (($mapped['condition'] ?? '') !== '') {
            $parsed = $this->parseCondition($mapped['condition']);

            if ($parsed === null) {
                $errors[] = 'État invalide : utilisez Bon, Usé mais utilisable ou Endommagé mais utilisable.';
            } else {
                $condition = $parsed;
            }
        }

        $attributes['condition'] = $condition->value;

        $category = $this->resolveReference($station, 'category', $mapped, $existing?->category);
        $location = $this->resolveReference($station, 'location', $mapped, $existing?->currentLocation);
        $attributes['category'] = $category['name'];
        $attributes['location'] = $location['name'];
        $errors = [...$errors, ...$category['errors'], ...$location['errors']];

        $validator = Validator::make(
            Arr::except($attributes, ['equipment_item_id', 'category', 'location']),
            StoreEquipmentItemRequest::fieldRules($station, $existing),
            StoreEquipmentItemRequest::fieldMessages(),
            [...StoreEquipmentItemRequest::fieldLabels(), 'asset_tag' => 'identifiant', 'name' => 'nom'],
        );
        $errors = array_values([...$errors, ...$validator->errors()->all()]);
        $willUpdate = $existing !== null && $mode === 'update';

        if ($existing !== null && (! Gate::allows('view', $existing) || ($willUpdate && ! Gate::allows('update', $existing)))) {
            $errors[] = 'Vous ne disposez pas des droits nécessaires pour ce matériel.';
        }

        return [
            'identity' => mb_strtolower($assetTag),
            'attributes' => $attributes,
            'errors' => $errors,
            // The contract carries an integer marker; the ULID of the item travels in the attributes.
            'existing_id' => $existing === null ? null : 1,
            'fingerprint' => $existing === null ? null : hash('sha256', serialize($existing->getRawOriginal())),
            'cells' => [
                $assetTag,
                $attributes['name'],
                $category['label'],
                $location['label'],
                $condition->label(),
            ],
        ];
    }

    public function apply(array $row): void
    {
        [$actor, $station] = $this->context();
        $data = $row['attributes'];
        $payload = StoreEquipmentItemRequest::withAmountsInCents([
            ...Arr::only($data, ['asset_tag', 'name', 'condition', 'purchase_price', 'replacement_value', ...self::TEXT_FIELDS, ...self::DATE_FIELDS]),
            'equipment_category_id' => $this->categoryId($station, $data['category'] ?? null),
            'current_location_id' => $this->locationId($station, $data['location'] ?? null),
        ]);

        if ($row['action'] === 'create') {
            Gate::authorize('create', EquipmentItem::class);
            $this->save->handle($station, $actor, $payload);

            return;
        }

        $equipmentItem = EquipmentItem::query()
            ->where('station_id', $station->id)
            ->findOrFail(Arr::string($data, 'equipment_item_id'));
        Gate::authorize('update', $equipmentItem);
        $this->save->handle($station, $actor, $payload, $equipmentItem);
    }

    /**
     * @return array{0: User, 1: Station}
     */
    private function context(): array
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);
        $station = $actor->currentStation;
        abort_unless($station instanceof Station, 403);

        return [$actor, $station];
    }

    /**
     * Name of the category or location a row points to, with the label shown in the preview.
     *
     * @param  array<string, string>  $mapped
     * @return array{name: string|null, label: string, errors: list<string>}
     */
    private function resolveReference(Station $station, string $field, array $mapped, EquipmentCategory|Location|null $current): array
    {
        if (! array_key_exists($field, $mapped)) {
            return ['name' => $current?->name, 'label' => $current->name ?? '—', 'errors' => []];
        }

        $name = $mapped[$field];

        if ($name === '') {
            return ['name' => null, 'label' => '—', 'errors' => []];
        }

        $found = $this->findByName($station, $field, $name);

        if ($found !== null) {
            return ['name' => $found->name, 'label' => $found->name, 'errors' => []];
        }

        $isCategory = $field === 'category';

        if (mb_strlen($name) > 120) {
            return ['name' => $name, 'label' => Str::limit($name, 40), 'errors' => [
                $isCategory ? 'Le nom de la catégorie dépasse 120 caractères.' : 'Le nom de l’emplacement dépasse 120 caractères.',
            ]];
        }

        if (! Gate::allows('create', $isCategory ? EquipmentCategory::class : Location::class)) {
            return ['name' => $name, 'label' => $name, 'errors' => [
                $isCategory
                    ? "Catégorie inconnue : « {$name} ». Créez-la d’abord dans les paramètres de la station."
                    : "Emplacement inconnu : « {$name} ». Créez-le d’abord dans les paramètres de la station.",
            ]];
        }

        return ['name' => $name, 'label' => $name.($isCategory ? ' (nouvelle)' : ' (nouveau)'), 'errors' => []];
    }

    private function findByName(Station $station, string $field, string $name): EquipmentCategory|Location|null
    {
        $this->references[$field] ??= $field === 'category'
            ? $station->equipmentCategories()->get(['id', 'name'])
            : $station->locations()->get(['id', 'name']);
        $needle = Str::lower(trim($name));

        return $this->references[$field]->first(fn (EquipmentCategory|Location $record): bool => Str::lower($record->name) === $needle);
    }

    private function categoryId(Station $station, mixed $name): ?int
    {
        if (! is_string($name) || $name === '') {
            return null;
        }

        $category = $this->findByName($station, 'category', $name);

        if ($category === null) {
            Gate::authorize('create', EquipmentCategory::class);
            $category = $station->equipmentCategories()->create(['name' => $name]);
            unset($this->references['category']);
        }

        return $category->id;
    }

    private function locationId(Station $station, mixed $name): ?int
    {
        if (! is_string($name) || $name === '') {
            return null;
        }

        $location = $this->findByName($station, 'location', $name);

        if ($location === null) {
            Gate::authorize('create', Location::class);
            $location = $station->locations()->create(['name' => $name, 'type' => LocationType::Storage]);
            unset($this->references['location']);
        }

        return $location->id;
    }

    private function parseCondition(string $value): ?EquipmentCondition
    {
        $needle = Str::lower(Str::ascii(trim($value)));

        foreach (EquipmentCondition::cases() as $condition) {
            if (in_array($needle, [$condition->value, Str::lower(Str::ascii($condition->label()))], true)) {
                return $condition;
            }
        }

        return match ($needle) {
            'use', 'usee' => EquipmentCondition::Worn,
            'endommage', 'endommagee' => EquipmentCondition::DamagedUsable,
            default => null,
        };
    }

    private function parseDate(string $value): ?string
    {
        foreach (['Y-m-d', 'd.m.Y', 'd/m/Y'] as $format) {
            try {
                $date = CarbonImmutable::createFromFormat('!'.$format, trim($value));
            } catch (Throwable) {
                continue;
            }

            if ($date !== null && $date->format($format) === trim($value)) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }
}
