# Student ID card desktop API

The ID Maker uses the authenticated desktop API with Sanctum and the selected
school context (`X-KoAkademy-School`, when applicable). These routes require an
administrator, developer, registrar, or assistant registrar with access to the
student's school. The path uses the internal numeric student record key, not
the printed student number. An active student in another selected school is
not exposed through these routes.

Base path: `/api/v1/admin/students/{student}/id-card`

- `GET /signature`: private, no-store PNG, or 404 when no usable signature is
  present. Until a desktop signature is saved, the API can read a valid legacy
  PNG under the student's signature directory on the configured private disk.
- `POST /signature`: multipart `signature` (PNG, up to 2 MiB, up to
  2048 × 2048 pixels) and `operation_id` (client-generated UUID). The result
  is a `signature_updated` audit event. The signature is decoded with PHP GD
  for validation. This operation replaces the dedicated ID Maker signature; it
  does not modify the legacy web signature or the student's academic record.
- `GET /events?page=1&per_page=50`: 1–50 events per page (50 by default), newest first, with `data`, `links`
  (prev/next) and `meta` (current_page/last_page/per_page/total).
- `POST /events`: exactly `event_type` and `operation_id`. Allowed event types
  are `request_recorded`, `card_updated`, `pdf_exported`, and `print_confirmed`.
  These are operator/application reports, not proof of a physical print or a
  mutation of the KoAkademy student record. `signature_updated` is server-only.

The event response is `{"data":{"id":42,"operation_id":"<uuid>","event_type":"card_updated","actor_id":7,"occurred_at":"2026-12-10T08:00:00+00:00"}}`.
Writes return 201 for a new event or 200 for an exact replay. Reusing the
operation UUID for a different actor, event, or signature within the same
school/student returns 409. Save a new UUID for each deliberate operation,
and reuse that UUID for retries only. Events cannot be updated or removed
through the API. Actor ID, school ID, student key and occurrence timestamp are
set by the server. Events do not contain photo or signature bytes, paths, card
data, or profile details. An internal keyed fingerprint prevents conflicting
signature replays and is omitted from responses.

Before releasing, review retention/access policy for the signature assets and
audit rows, confirm the private filesystem disk and PHP GD in staging, and run
the standard migration/deployment through the existing release process. Keep
a private file and database backup as they must be restored together.
