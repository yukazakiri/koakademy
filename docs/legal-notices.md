# Legal Notices & Enrollment Consent

Legal notices (Privacy Notice, Terms of Service, and enrollment consent wording) belong to each operator and institution, not to the application source code. Legal sufficiency of published notices and consent wording remains the operator's responsibility.

## Default Safe State

A fresh installation starts with all legal notices in the `unconfigured` state:

- No jurisdiction-specific law, regulator address, fixed date, or project support email is published by default.
- `/privacy-policy`, `/terms-of-service`, and the enrollment consent gate display an explicit unconfigured notice until an authorized operator publishes reviewed content or an external link.
- Setting a school's `country_code` to `PH` does **not** automatically publish any Philippine legal text.

## Configuring Legal Notices

Authorized administrators with `View:SystemManagementLegalNotices` / `Update:SystemManagementLegalNotices` can configure notices under:

`System Management -> Legal Notices` (`/administrators/system-management/legal-notices`)

### Scopes

- **Installation default (`installation`)**: Fallback for deployments without a school-specific override.
- **Per-school (`school:{id}`)**: Overrides the installation default for a specific institution. School-scoped operators can manage only their assigned school.

On public routes (`/privacy-policy`, `/terms-of-service`, `/enrollment`), passing `?school=<id>` resolves that active school's notice. Invalid or inactive school IDs fail closed to a safe unconfigured state without leaking school metadata.

### Publication Modes

Each document (`privacy` and `terms`) supports:

- `unconfigured`: Safe default state before legal review.
- `custom`: Operator-authored plain text or Markdown (rendered with raw HTML escaped and strict URL filtering).
- `external_url`: Validated `http://` or `https://` link (rejects `javascript:`, `data:`, `vbscript:`, protocol-relative URLs, backslashes, and control characters) with an optional summary excerpt.

### Opt-in Philippine Example Template

An example Philippine DPA (RA 10173) template is available only via explicit operator opt-in in the editor. It ships with empty contact fields, no hardcoded effective dates, and bracketed placeholders (including governing location) so operators must review and replace every placeholder with legal counsel before publishing.

## Auditable Enrollment Consent Records

Public applicant submissions (`POST /enrollment`) and continuing student re-enrollments (`POST /enrollment/continuing`) continue updating `students.privacy_consent_at`, `marketing_consent`, and `marketing_consent_at`, and additionally append an immutable record to `enrollment_consent_records` containing:

- `flow` (`public_applicant` or `continuing_enrollment`)
- `school_id`, `student_id`, and `student_enrollment_id` (when created)
- `notice_scope`, `notice_configuration_id`, `notice_mode`, `notice_version`, `notice_effective_date`, and `notice_url`
- `notice_content_sha256` (deterministic SHA-256 of the server-resolved notice)
- `notice_snapshot` (bounded metadata snapshot, including `body_sha256` for inline content)

The enrollment frontend submits `legal_notice_hash`; if an operator updates a notice while a student is completing the form, the server rejects the stale submission with a validation error so the student can reload and review the current notice first.

## Note on Authenticated API Continuing Enrollment

The authenticated API endpoint `StudentEnrollmentApiController::submit()` currently preserves its existing request contract and does not yet validate or persist legal consent parameters. Adding consent handling there should be tracked as a separate API versioning change so existing clients are not broken silently.
