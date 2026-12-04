---
paths:
  - '{app/Actions/Notifications/**,config/notifications.php}'
---

# Notifications

## Material events notify through ImportantEventNotifier
Material notifications go through ImportantEventNotifier → SendNotification with context station_id and kind (plus reservation_id/issue_id/reminder_key); reserved keys category/title/body/action_path always win and context values must be scalar. Categories: reservations, equipment, operations. Disabled users are never recipients. Only station invitations keep a dedicated mail.
