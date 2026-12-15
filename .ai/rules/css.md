---
paths:
  - '{resources/js/pages/**,resources/js/components/**,resources/js/layouts/settings/**,resources/css/app.css}'
---

# Css

## Workspace pages share one container, header and button standard
Authenticated workspace pages (not public, auth, error or print pages) follow one layout standard:
- Container: exactly one element with `admin-page flex flex-1 flex-col`. Width (1600px), padding and gap come from `.admin-workspace .admin-page` in resources/css/app.css; never add `max-w-*`, `p-*` or `gap-*` to it (only `pb-*` to clear a sticky bottom bar). Narrow an inner block, never the page.
- Header: `<PageHeader>` from `@/components/application` is the first child and holds the only h1; buttons go in `#actions`, kicker text in the `eyebrow` prop.
- Buttons: use the shared `<Button>` with variant/size only, no height, padding, radius or colour classes. Primary = default variant (one per header, form or dialog, placed last); secondary, back, cancel = `outline`; confirming destructive = `destructive`; row, toolbar and card-header actions = `size="sm"` or `icon-sm`; `size="lg"` only in sticky bottom bars of touch flows. Active toggles and tabs = `outline`, inactive = `ghost`. No `variant="secondary"` on Buttons.
- Touch targets: 44px comes from the `(pointer: coarse)` rule in app.css; do not add `min-h-11` to Buttons.
