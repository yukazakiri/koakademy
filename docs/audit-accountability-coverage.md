# Audit accountability coverage

The central activity log records business model events and explicit actions, not raw HTTP bodies. Web, REST, and MCP investigators use the same authorization and event-time school boundary. Instance administrators can inspect unclassified legacy events only in all-school context; no school is inferred from a present-day relationship. A legacy event with unknown ownership must not be assigned a school by guessing.

## Investigation

* Web: Administration → Audit Logs. Filter by exact record, historical parent class, actor, request ID, action and date.
* REST: `GET /api/v1/admin/audit-logs` and `GET /api/v1/admin/audit-logs/export`, with the same query fields and access rules.
* MCP: `query-audit-logs-tool` accepts activity record type/key, class ID, event, dates, actor and request ID. Invocation logs and data changes share a request ID where HTTP context exists.
* UUID subjects preserve their key in `audit_subject_key`; the legacy numeric morph ID is null. The viewer should use the historical key.

## Coverage registry (initial)

| Mutation family | Current mechanism | Remaining work |
|---|---|---|
| Class, schedule, class enrollment | Explicit logged fields, bulk grade finalization, AI/MCP schedule paths, bulk faculty assignments, class archive/restore child events and permanent-deletion child identifiers | Inventory remaining raw writes and cascades (including LMS/attendance hard-deletion evidence) |
| LMS post, topic, comments, submission/attempt, grading config/categories | Model events, selected bulk paths | Other bulk/quiet paths; guarded content revision access |
| Attendance | Model events, bulk prefill and individual session record deletion | Other imports and cascades |
| Student profile | Model events and explicit web/API related-field history | Import/sync paths and direct DB writes |
| Enrollment | Model events and existing domain workflow events | Unified workflow-event queries and queues |
| Financial payments | Explicit cashier, tuition adjustment and enrollment payment/reversal activity plus existing ledger/revisions | Other refund/void paths and financial entry points; unified ledger view |
| Curriculum, faculty, rooms, departments, schools | Explicit model fields | Bulk operations, custom fields, SHS-specific models |
| Account role assignments | Shared role service and web role/permission lifecycle events | Other grant APIs, Filament actions, setup and module-provisioning paths |
| MCP and AI module bridge | Invocation and data event request correlation, selected bulk fixes | Every mutation tool and external module contract |
| System settings, jobs, imports | Existing scattered domain logs | Coverage inventory and initiating actor propagation |
| Evidence integrity | Retention holds in application cleanup; write operations denied by policy | Database-level append-only grants, cryptographic integrity verification, archive and recovery policy |

Sensitive related profile changes identify fields and record IDs, not their private values. LMS content and answers are redacted in the general audit log; the relevant domain records remain the source of authorized content/revisions. This is not a compliance certification or a guarantee of complete mutation coverage. Database-level writes outside the application and unclassified historical records still require separate controls.

## Required regression checks

Test cross-school visibility and transfer, UUID subjects, actor snapshots, class deletion/moves, raw/bulk updates, redaction, role escalation, retention hold, web/API/MCP access parity and correlation. Run the existing PHP and frontend CI before deploying. A failed audit log write should roll back high-risk operations that are recorded within the same transaction; independently configured log database connections need explicit transactional design.


## CI mutation candidate guard

`python3 scripts/audit/check-mutation-coverage.py --report` lists potentially event-bypassing PHP calls across application, routes and bundled module source (including API and MCP). CI compares per-file/method candidate counts to `scripts/audit/mutation-baseline.json`. An increase or reduction requires an explicit baseline adjustment: inspect the exact mutation, supply a business audit event or document its reason for exclusion, add a regression test for sensitive changes, then regenerate the baseline with `--write-baseline`. Review the baseline diff as part of code review.

The baseline is an inventory, not an approval or proof of coverage. The heuristic can miss dynamic calls, aliases, raw SQL, cascades, external modules, and data changes hidden behind variables; it can also flag operations already covered by explicit domain events. Counts can conceal same-file substitutions. Runtime evidence, manual reviews and database protections remain necessary.


## Failed request evidence

The global HTTP outcome middleware records denied and rate-limited API/MCP requests, server errors, and other unsuccessful HTTP mutations in the central `security-request` log. It observes the final response even when authentication, tenant selection, throttling or validation stops dispatch. It records only the status, duration, authenticated actor (if known), verified tenant (if established), route name, method, source and server-generated request ID. It never copies bodies, credentials, URLs, headers or exception text. Unattributed events are instance-only. JSON-RPC tool failures returned with HTTP 200 remain in the MCP invocation log; use the shared request ID for correlation. This is not an audit of every successful read.


Queued single and bulk section transfers attach the initiating user ID and job ID to business audit events without authenticating the worker. Where the user no longer exists, the original numeric ID remains in historical context; identity and role are resolved at execution time, not captured at dispatch. The former class also receives a transfer-out event for investigation. Other queues and cross-class mutations still require equivalent contracts.


## Optional event integrity verification

Set `AUDIT_INTEGRITY_KEY` to a dedicated random secret (at least 32 characters) in the application environment, using your secret manager; keep a protected copy separate from database backups. New application-generated activity entries are HMAC-SHA-256 sealed into the dedicated `audit_integrity_hash` column (independent of third-party plugin hashes). The viewer, REST, CSV and MCP expose a consistent integrity status. Run `php artisan audit:verify-integrity` to verify signed events read-only, or `php artisan audit:verify-integrity --from-id=FIRST_SIGNED_ID --require-signed` to also fail on unsigned events in the selected range. Legacy entries remain unsigned; do not retroactively certify them. Retention hold is deliberately mutable and excluded from the signature.

This is per-row tamper detection, not an append-only ledger, and does not detect every deleted or replayed signed row. Do not rotate the key without an explicit archival/key-versioning procedure; old signatures need the original secret. Keep the key outside the database. A compromised application with the key can forge events. For production database protection, provision a non-owner runtime role with only SELECT/INSERT on audit evidence, a separately authorized maintenance role for retention/holds, and a migration owner. Validate retention and migrations in staging before revoking grants; never give the runtime role superuser, ownership, or TRUNCATE privileges. External immutable exports/checkpoints remain necessary to detect row removal.


## Sensitive access

An explicit allowlist of named web/API routes records successful sensitive HTTP responses (student profiles, enrollment, finance, signatures, document dossiers/files, class-list exports and regulatory reports). A selected response is evidence of the server responding, not proof the client saved, viewed or printed the bytes. Audit targets are scoped model IDs where resolvable; no record contents, search terms, query strings, tokens, or raw file paths are copied. Unresolved report targets are action-level evidence. Successful cached 304 responses and HEAD requests are not treated as deliveries. This is a first allowlist, not coverage of every sensitive read. Audit write failures are reported to operational logs rather than changing an already-delivered response.


Selected MCP student profile, finance, statement of account, enrollment investigation, subject/grade, schedule and enrollment-audit reads produce central sensitive-access events after authorization and successful data preparation. The resolved model is the subject, rather than an ambiguous student number or free-text search. Existing MCP invocation records provide the request correlation and outcome separately.

### Database privilege preflight

Run `php artisan audit:check-db-privileges` from **each ordinary production runtime environment** (web, REST/MCP and ordinary queue workers), after migrations. The command inspects effective PostgreSQL privileges for both audit tables, without writing records or changing permissions. It fails on non-PostgreSQL connections, missing relations, missing read/insert permissions, ownership or membership in the owning role, superuser or role-creation authority, and update/delete/truncate/trigger grants. A passing check is not proof against privileged stored procedures, indirect role escalation, infrastructure compromise, missing sequence privileges or event deletion by an authorized maintenance role.

Use distinct migration-owner, application runtime, and narrowly scoped audit-maintenance credentials. Never grant audit-table ownership to the runtime role. Keep automated activity cleanup disabled until an isolated retention worker and approved retention policy are configured; normal runtime credentials must never delete audit data. Do not run privilege changes against an existing production database without staging verification and a rollback plan.

### Isolated audit retention worker

For an installation using dedicated runtime and maintenance roles, configure `AUDIT_ISOLATED_RETENTION=true` in all processes. Activity cleanup is then dispatched only to the reserved `audit-maintenance` queue; a synchronous or unsupported queue connection is rejected. Keep `AUDIT_RETENTION_WORKER=false` in the normal web, API, MCP, scheduler and Horizon environments. Run a separate persistent worker (for example, `php artisan queue:work redis --queue=audit-maintenance --timeout=60 --tries=5`) with `AUDIT_RETENTION_WORKER=true`, the same queue connection, a separate config cache and narrowly scoped maintenance database credentials. Do not route this queue to ordinary Horizon workers. Existing queued activity cleanup jobs on the default queue fail rather than deleting evidence after isolation is enabled. The worker flag is a deployment safeguard, not a database permission boundary; verify ordinary runtime privileges independently. Without the opt-in setting, existing queue behavior is unchanged.

Audit investigation reads through the web viewer, REST and MCP now produce `audit-access / audit_logs_queried` events after assembling the result. CSV exports record an `audit_export_requested` event and the frozen maximum matching activity ID before streaming, and a separate `audit_export_generated` event with the number of successfully written rows if generation completes. Neither event certifies client receipt. These records preserve the authorized school or instance scope, result counts where available, filter names and narrowly shaped identifier/date filters. Search text, arbitrary filter strings and returned evidence contents are not copied. The current request's event is not included in its own result snapshot.

### Automated integrity monitoring

After the signing cutover has been verified and the initial signed activity ID recorded independently, set `AUDIT_INTEGRITY_MONITOR_FROM_ID` to that positive ID. The scheduler runs the read-only verifier daily at 03:15 in the application scheduler's timezone, using a fixed upper ID captured at the start of the verification run. A failed check emits the critical operational event `audit.integrity_monitor_failed`; alert on this event in the school's independent monitoring system. The monitor is off by default and an invalid configured ID is reported. Manual verification also accepts `--to-id` for a bounded investigation and rejects an empty range when `--require-signed` is set. Individual event HMACs do not prove that rows have not been deleted, replayed or omitted; independent external checkpoints/backups and evidence reconciliation remain necessary.


### Student-clearance audit gap

The legacy `StudentClearance` model now logs creates, updates and deletes with student ownership resolved at event time, previous/current clearance state, academic period and actor. Private remarks are redacted before storage. The AI batch-clearance tool no longer performs an event-bypassing update: it requires a verified active school, locks the student and clearance rows, rejects an entire batch containing unavailable or out-of-school IDs, and records each successful model mutation. The existing approval requirement is unchanged. The disabled legacy Filament bulk-clearance page and the student-data transfer/purge bulk paths still require review before claiming full clearance coverage.

Grade-release clearance is a distinct workflow. Its central audit event now includes the previous and resulting clearance status, approving actor and time, and a flag indicating remarks changed. Private remarks remain in the existing grade-release domain record for authorized access, not the general audit event description or properties.
