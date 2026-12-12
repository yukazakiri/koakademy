# Desktop workflow capabilities, version 1

Authenticated `GET /api/v1/desktop/bootstrap` and successful `PUT /api/v1/admin/context` return an additive field:

```json
{
  "data": {
    "desktop_capabilities": {
      "version": 1,
      "features": {
        "student_documents.hub": { "supported": true, "permitted": false }
      }
    }
  }
}
```

- `supported` indicates that all named API routes for the workflow are registered on this server. It does not indicate the health of PDF generators, queues, mail, or other runtime dependencies.
- `permitted` is evaluated separately, using the current operator's workflow-level role and token abilities in the resolved API school context. It does not permit an operation on a specific student, term, document revision, or other record. Every endpoint still checks access, scope, data validity, and business rules.
- An absent field, unknown version, or absent feature is **unknown**, not an explicit denial. Existing clients may ignore the field. New clients should continue to honor endpoint errors and never probe a mutating endpoint for support.
- Keep hints scoped to the server, authenticated identity, and school. Replace them on a successful context update or bootstrap refresh; do not let an offline hint enable writes.

| Feature key | API workflow |
| --- | --- |
| `student_documents.hub` | Documents compliance matrix |
| `student_documents.dossier` | A student's document metadata |
| `student_documents.review` | Fixed requirement review actions |
| `grades.release` | Selected-term publish, unpublish, and notification retry |
| `grades.clearance` | Selected-term grade clearance |
| `student_operations.batch_import` | Bulk student validation and commit |
| `student_operations.bulk_email` | Bulk student email |
| `student_operations.duplicates_scan` | Duplicate scan |
| `student_operations.duplicates_merge` | Duplicate scan, preview, and merge |
| `student_operations.program_shift` | Program subjects and program change |
| `student_operations.student_id_changes` | Change or restore the student ID |
| `student_operations.permanent_delete` | Permanent student deletion |
