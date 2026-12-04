---
paths:
  - 'app/Policies/**'
---

# App Policies

## Material policies combine Spatie permissions with station membership
Every material policy ability = Spatie permission (declared in PERMISSIONS with French PERMISSION_DESCRIPTIONS) AND the old station rule (same current_station_id, managesStation/ownsStation/canSelfServiceFor). Members get the baseline role config('stations.team_role') ("Équipe de station", all material permissions) via EnsureStationTeamRole/AssignStationTeamRole. Administrator has no membership bypass (no Gate::before).
