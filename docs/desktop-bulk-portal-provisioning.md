# Desktop bulk student portal provisioning

An authenticated registrar or administrator can provision a batch of up to **25** active student records in the selected school with the existing route:

```http
POST /api/v1/admin/students/bulk-action
Content-Type: application/json

{"action":"provision_portal","student_ids":[42,43]}
```

An active record here means a non-archived record. Only its saved email is used. The action does not link by email, rotate an existing account's password, set email verification, or send an activation email. The initial password is randomly generated and never returned. Students still need the school's approved password setup or reset process.

The response contains a human-readable `message` and `data` with `action`, `affected` (new accounts only), `skipped`, `failed`, and a request-order `results` array. IDs repeated in the input appear once in the receipt. Each result contains only the requested `student_id` and a status:

- `created`: account created and linked with the school and appropriate student role.
- `already_linked`: an existing student link was left unchanged.
- `invalid_email`: the saved email is missing or invalid.
- `email_conflict`: the email is already used by an account or another active student record in the school.
- `unavailable`: the record is missing, archived, or not in the selected school.
- `failed`: an unexpected row failure; that row was rolled back.

A valid batch returns HTTP 200 with actual row outcomes, even if some were skipped or failed. When the caller lacks permission, the API returns 403. An invalid selection or lack of a selected school returns 422 before writes. Replaying a batch leaves previously created accounts unchanged.
