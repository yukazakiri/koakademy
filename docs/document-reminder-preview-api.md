# Documents Hub: cohort reminder preview

`POST /api/v1/admin/students/documents/bulk-remind/preview` is a **preview only**. It never sends or enqueues reminders. The caller needs the same student-update access as the reminder action and an active organization context. Results are limited to that organization.

Send JSON with the required `document_key` and the same optional Documents Hub filters: `search`, `student_type`, `course_id`, `year_level`, `compliance` and `missing_doc`. The preview handles a filtered cohort, not a list of `student_ids`. Recipient rules match the existing column cohort: the named slot must strictly be missing; pending, verified, waived and rejected slots are not eligible.

The response includes only `data.document_key`, `data.examined_count`, `data.eligible_count`, `data.has_more` and `data.next_after_student_id`. Counts cover the current page, not the whole cohort, and eligibility is not a delivery guarantee. The page contains at most `per_page` candidate records (default and maximum 100). If `has_more` is true, repeat the same filters with `after_student_id` set to the returned cursor, including when a page has no eligible recipients. No student identities or contact details are returned apart from the cursor. Responses are not cacheable.

Do not use a preview (or cursor) as permission to send. A separate reviewed send workflow should bind a short-lived, replay-safe token to the authenticated operator, school, exact normalized filters/document, and the confirmed recipient set or its version. Before sending, validate the binding and recheck eligibility; scope/recipient changes should require confirmation again. This change does not add a send token or modify the existing send API.
