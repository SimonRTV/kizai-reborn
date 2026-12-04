---
paths:
  - '{app/Actions/Media/**,app/Models/Media.php}'
---

# Models

## Station-aware serving of catalog images and evidence media
Catalog images (EquipmentItem, Kit) and evidence photos (ConditionReport) are served by station-aware controllers through ServeStationMedia, not /files/{media}. Media attached to a ConditionReport is evidence: excluded from MediaLibrary listings/stats/tags and immutable (MediaPolicy update/delete false). media_attachments.attachable_id is string(36) for ULID owners; PostgreSQL is not supported.
