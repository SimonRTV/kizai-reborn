---
paths:
  - 'app/Policies/**'
---

# App Policies

## Material policies combine Spatie permissions with station membership
Every material policy ability = Spatie permission (declared in PERMISSIONS with French PERMISSION_DESCRIPTIONS) AND the old station rule (same current_station_id, then `$user->canInStation($station, StationCapability::X)` or canSelfServiceFor; membership roles are manager, technician, member). Managers hold every StationCapability; each station's managers choose which ones technicians and members get (stations.role_capabilities stores only the differences from StationCapability::defaultRoles(), edited at station/settings/roles). Keep managesStation for what stays manager-only: station settings, members, invitations, role rights, locations and categories. Never test the role directly for a material ability, and pick notification recipients with Station::rolesAllowedTo(). Members get the baseline role config('stations.team_role') ("Équipe de station", all material permissions) via EnsureStationTeamRole/AssignStationTeamRole. Administrator has no membership bypass (no Gate::before).
