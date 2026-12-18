<?php

namespace App\Policies;

use App\Enums\StationCapability;
use App\Models\Media;
use App\Models\User;

class MediaPolicy
{
    public const VIEW = 'media.view';

    public const CREATE = 'media.create';

    public const UPDATE = 'media.update';

    public const DELETE = 'media.delete';

    public const MANAGE_ALL = 'media.manage_all';

    public const PUBLISH = 'media.publish';

    public const MANAGE_FOLDERS = 'media.manage_folders';

    /** @var list<string> */
    public const PERMISSIONS = [self::VIEW, self::CREATE, self::UPDATE, self::DELETE, self::MANAGE_ALL, self::PUBLISH, self::MANAGE_FOLDERS];

    /** @var array<string, string> */
    public const PERMISSION_DESCRIPTIONS = [
        self::VIEW => 'Consulter ses fichiers et les télécharger.',
        self::CREATE => 'Importer des fichiers dans la médiathèque.',
        self::UPDATE => 'Modifier les informations de ses fichiers.',
        self::DELETE => 'Supprimer ses fichiers inutilisés.',
        self::MANAGE_ALL => 'Accéder aux fichiers de tous les utilisateurs avec les opérations autorisées.',
        self::PUBLISH => 'Rendre un fichier accessible publiquement.',
        self::MANAGE_FOLDERS => 'Créer, renommer, déplacer et supprimer les dossiers partagés de la médiathèque.',
    ];

    /** @var list<string> */
    public const SENSITIVE_PERMISSIONS = [self::DELETE, self::MANAGE_ALL, self::PUBLISH];

    public function viewAny(User $user): bool
    {
        return $user->can(self::VIEW);
    }

    /**
     * Evidence photos are served only by the station-aware evidence route, never through the library file routes.
     */
    public function view(User $user, Media $media): bool
    {
        return $user->can(self::VIEW) && $this->ownsOrManages($user, $media) && ! $media->isEvidence();
    }

    public function create(User $user): bool
    {
        return $user->can(self::CREATE);
    }

    /**
     * Evidence photos of condition reports are immutable: no edit, replace or publish.
     * Catalog images can only be changed by a manager of the station owning the equipment or kit.
     */
    public function update(User $user, Media $media): bool
    {
        return $user->can(self::UPDATE)
            && $this->ownsOrManages($user, $media)
            && ! $media->isEvidence()
            && $this->managesCatalogOwners($user, $media);
    }

    public function delete(User $user, Media $media): bool
    {
        return $user->can(self::DELETE)
            && $this->ownsOrManages($user, $media)
            && ! $media->isEvidence()
            && $this->managesCatalogOwners($user, $media);
    }

    /**
     * Station rule for catalog images: every equipment item or kit using the file must belong to the user's
     * current station, which the user manages, and the user needs the matching catalog permission.
     */
    private function managesCatalogOwners(User $user, Media $media): bool
    {
        $equipmentStationIds = $media->relationLoaded('equipmentItems')
            ? $media->equipmentItems->pluck('station_id')
            : $media->equipmentItems()->pluck('equipment_items.station_id');
        $kitStationIds = $media->relationLoaded('kits')
            ? $media->kits->pluck('station_id')
            : $media->kits()->pluck('kits.station_id');

        if ($equipmentStationIds->isEmpty() && $kitStationIds->isEmpty()) {
            return true;
        }

        if ($equipmentStationIds->isNotEmpty() && ! $user->can(EquipmentItemPolicy::MANAGE)) {
            return false;
        }

        if ($kitStationIds->isNotEmpty() && ! $user->can(KitPolicy::MANAGE)) {
            return false;
        }

        $station = $user->currentStation;
        $stationIds = $equipmentStationIds->merge($kitStationIds)->map(fn (mixed $id): int => (int) $id)->unique();

        return $station !== null
            && $stationIds->every(fn (int $stationId): bool => $stationId === $station->id)
            && $user->canInStation($station, StationCapability::ManageCatalog);
    }

    private function ownsOrManages(User $user, Media $media): bool
    {
        return $media->uploaded_by === $user->id || $user->can(self::MANAGE_ALL);
    }
}
