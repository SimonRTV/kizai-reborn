<?php

namespace App\Policies;

use App\Models\Station;
use App\Models\User;

class StationPolicy
{
    public const CREATE = 'stations.create';

    public const MANAGE = 'stations.manage';

    public const ADMINISTER = 'stations.administer';

    /** @var list<string> */
    public const PERMISSIONS = [self::CREATE, self::MANAGE, self::ADMINISTER];

    /** @var array<string, string> */
    public const PERMISSION_DESCRIPTIONS = [
        self::CREATE => 'Créer un nouvel espace de station.',
        self::MANAGE => 'Administrer les paramètres, membres, invitations et droits des rôles d’une station.',
        self::ADMINISTER => 'Superviser toutes les stations (nommer un responsable, archiver, réactiver) et créer une station supplémentaire sans en gérer une (réservé à l’administration).',
    ];

    /** @var list<string> */
    public const SENSITIVE_PERMISSIONS = [self::MANAGE, self::ADMINISTER];

    /**
     * Administrator-level permissions that the baseline station team role never receives.
     *
     * @var list<string>
     */
    public const ADMINISTRATION_PERMISSIONS = [self::ADMINISTER];

    /**
     * Managers of the active station may create another station; a user without a station only creates the very first one.
     *
     * Once a station exists, station-less users join it through an invitation (or automatic membership) instead of
     * opening a parallel workspace. Members whose stations are all archived wait for a restore rather than opening a
     * new one. Holders of the administrator-level permission may always create a station.
     */
    public function create(User $user): bool
    {
        if (! $user->can(self::CREATE)) {
            return false;
        }

        if ($user->can(self::ADMINISTER)) {
            return true;
        }

        $station = $user->resolveCurrentStation();

        if ($station !== null) {
            return $user->managesStation($station);
        }

        if ($user->stations()->exists()) {
            return false;
        }

        return ! Station::query()->whereNull('archived_at')->exists();
    }

    /**
     * Platform oversight of every station (list, name a manager, archive, restore) without being a member.
     */
    public function administer(User $user): bool
    {
        return $user->can(self::ADMINISTER);
    }

    /**
     * Switching and viewing a station only requires membership.
     */
    public function view(User $user, Station $station): bool
    {
        return $user->belongsToStation($station);
    }

    public function update(User $user, Station $station): bool
    {
        return $user->can(self::MANAGE) && $user->managesStation($station);
    }

    /**
     * Managers decide what the technicians and members of their station may do.
     */
    public function manageRoles(User $user, Station $station): bool
    {
        return $user->can(self::MANAGE) && $user->managesStation($station);
    }

    public function manageMembers(User $user, Station $station): bool
    {
        return $user->can(self::MANAGE) && $user->managesStation($station);
    }

    /**
     * Managers manage every member of their station, other managers included.
     */
    public function manageMember(User $user, Station $station, User $member): bool
    {
        return $this->manageMembers($user, $station) && $member->belongsToStation($station);
    }
}
