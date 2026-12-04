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
        self::MANAGE => 'Administrer les paramètres, membres et invitations d’une station.',
        self::ADMINISTER => 'Superviser toutes les stations (nommer un propriétaire, archiver, réactiver) et créer une station supplémentaire sans en posséder une (réservé à l’administration).',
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
     * Owners of the active station may create another station; a user without a station only creates the very first one.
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
            return $user->ownsStation($station);
        }

        if ($user->stations()->exists()) {
            return false;
        }

        return ! Station::query()->whereNull('archived_at')->exists();
    }

    /**
     * Platform oversight of every station (list, name an owner, archive, restore) without being a member.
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
        return $user->can(self::MANAGE) && $user->ownsStation($station);
    }

    public function manageMembers(User $user, Station $station): bool
    {
        return $user->can(self::MANAGE) && $user->managesStation($station);
    }

    /**
     * Owners manage everyone; managers only manage plain members.
     */
    public function manageMember(User $user, Station $station, User $member): bool
    {
        if (! $this->manageMembers($user, $station)) {
            return false;
        }

        $memberRole = $member->membershipFor($station)?->getAttribute('role');

        return $memberRole !== null
            && ($user->ownsStation($station) || $memberRole === 'member');
    }
}
