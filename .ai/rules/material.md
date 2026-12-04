---
paths:
  - 'routes/material/**'
---

# Material

## One material route file per feature package, station-scoped
Each feature package owns one routes/material/<file>.php required at the end of routes/web.php. Station-scoped routes use the EnsureActiveStation middleware class (no alias). Records of another station return 404 before the policy's 403 (abort_unless($model->station_id === $station->id, 404)). Route names and URIs keep the old Kizai ones.
