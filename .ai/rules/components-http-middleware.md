---
paths:
  - '{resources/js/components/AppSidebar.vue,app/Http/Middleware/HandleInertiaRequests.php}'
---

# Components Http Middleware

## Server-built material navigation gated by auth.can
Material sidebar items come from BuildMaterialNavigation, shared as navigation.material ({key,title,href,icon,group}); an item appears only when its auth.can ability is true and Route::has(name). auth.can material keys, auth.stations/activeStation/membership are lazy closures. AppSidebar uses explicit groups (Espace de travail, Administration), not icon-identity filtering.
