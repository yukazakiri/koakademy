# ADR: Explicit school context and settings isolation

**Status:** Proposed; review required. No runtime or schema change is authorized by this record.

**Baseline:** KoAkademy v1.38.1, master b3a40fd4. This is a design document for maintainers, not a public promise about current behavior.

## Context

KoAkademy runs as a modular monolith with one application and database. Many school-owned records already have school identifiers and query scopes. However, selecting a school for a request, deciding whose data an operation may access, and deciding which configuration it should use are separate questions. Some existing code answers them through different implicit defaults. Treating those defaults as interchangeable risks running a valid action against the wrong school or applying the wrong academic, financial, or workflow configuration.

This proposal does not assert an observed cross-school disclosure. It identifies confirmed implementation behavior and proposes boundaries and verification before changing it.

### Evidence in the current code

| Evidence at baseline | What this means today |
| --- | --- |
| [SetTenantContext](../../app/Http/Middleware/SetTenantContext.php), [TenantContext](../../app/Services/TenantContext.php), [bootstrap/app.php](../../bootstrap/app.php) | The web context revalidates session selection and user preference/primary school; middleware ordering is designed to establish context before binding route models. API context is resolved after authentication. |
| [SetApiTenantContext](../../app/Http/Middleware/SetApiTenantContext.php) | Authenticated data routes accept an authorized X-KoAkademy-School header or the caller's primary organization. Eligible platform administrators without a primary organization receive explicitly marked global API access. Identity/organization-switch routes have a tenant-free exception. |
| [SchoolScope](../../app/Models/Scopes/SchoolScope.php), [BelongsToSchool](../../app/Models/Concerns/BelongsToSchool.php) | An existing context filters Eloquent queries even for privileged users. Required but missing context fails closed unless global API access was granted; context-free work and explicit scope removal can bypass the filter. The trait fills a missing school_id on creation but is not an authorization or cross-school relationship constraint. |
| [AuthorizesMcpRequests](../../app/Mcp/Concerns/AuthorizesMcpRequests.php) | Some unscoped platform reads fall back to the first active school or first available school. School-bound writes require a specific school; explicit token abilities, persona and permission checks still apply. |
| [GeneralSetting](../../app/Models/GeneralSetting.php), [migration adding school_id](../../database/migrations/2026_02_07_231503_add_school_id_to_general_settings_table.php) | The table has a nullable school foreign key, but the model is not school-scoped. firstOrCreateGlobal selects or restores an unqualified first row, so the existence of the column is not proof of per-school isolation. |
| [GeneralSettingsService](../../app/Services/GeneralSettingsService.php), [UserSetting](../../app/Models/UserSetting.php) | The service memoizes the global row and caches its ID using an installation-wide key. getCurrentSemester and getCurrentSchoolYearStart consult per-user preferences before the global calendar. getActiveSchoolId derives its result from user preferences or the primary school rather than the selected API context. UserSetting is keyed to a user, not to a user-school pair. |
| [GeneralSettingController](../../app/Http/Controllers/Api/V1/GeneralSettingController.php) | Existing REST settings endpoints operate on general-setting resources, and current service values reflect the above resolution semantics. Their documented routes are an existing compatibility surface, not proof they can safely be reinterpreted as school-local writes. |
| [StudentConfigurationService](../../app/Services/StudentConfigurationService.php), [student configurations migration](../../database/migrations/2026_11_01_000001_create_student_configurations.php) | Explicit scope keys (installation or school:id), a unique constraint, school-aware reads, and per-scope memoization already provide an example of separating configuration ownership. The migration seeds existing school scopes or an installation scope when no schools exist. |
| [GenerateAssessmentPdfJob](../../app/Jobs/GenerateAssessmentPdfJob.php), [AppServiceProvider](../../app/Providers/AppServiceProvider.php) | The PDF job prefers the enrollment's academic period but falls back to GeneralSettingsService if missing. TenantContext and GeneralSettingsService use scoped container bindings; the provider resets certain process-wide feature/spreadsheet state and clears context on impersonation. Audit all job entry points rather than assuming scoped bindings establish the intended context. |
| [McpMultiTenantIsolationTest](../../tests/Feature/Mcp/McpMultiTenantIsolationTest.php), [ManageStudentBatchSchoolContextTest](../../tests/Feature/Mcp/ManageStudentBatchSchoolContextTest.php), [Sec014SanctumSecurityTest](../../tests/Feature/SecurityAudit/Sec014SanctumSecurityTest.php) | Existing tests cover several school-isolation paths, unscoped MCP mutation refusal, non-default-school bulk student creation and REST token abilities. Retain and extend—not replace—these guarantees. |

## Proposed decision

Introduce an explicit, validated operation context at application boundaries and make settings ownership explicit. Retain the shared database and modular monolith. Do not introduce database-per-school routing or a parallel tenancy framework.

### 1. Separate identity, school selection, and authorization

An operation must declare one of these scopes before it touches school-owned data:

| Operation scope | Where it is used | Required checks |
| --- | --- | --- |
| School | Ordinary portal requests, enrollment, billing, admissions, grading, scheduling, documents, school-bound API/MCP, and their jobs | One accessible, active school; verified actor or authorized system task; action permission and any feature/license restrictions. |
| Multi-school report | Named, intentionally cross-school reporting endpoints only | Explicit set of schools; access, activity, feature/license checks for every school; explicit report period and aggregation rules. No ordinary mutation under this scope. |
| Installation | Platform configuration, deployment-wide capabilities and intentionally global system tasks | An independently authorized platform operation; no implicit exposure of school records. |
| Unresolved / identity-only | Login, token issuance/revocation, profile, organization selection, pre-school setup | No school-record read or write until a school scope is established. Public school flows must resolve the school independently. |

Derive a validated school context once, then pass it to services. A request header, route parameter, selected preference, job payload or MCP tool argument is a selection hint, not proof of membership or action permission. A school identifier alone is not an authorization grant.

- Web: preserve the authorized session/preference selection; validate it again on account change, impersonation, switch, membership change and school deactivation. Keep model binding after validation.
- REST: preserve authorized primary-school defaults for single-school clients and compatibility. An explicit school header always wins over the primary/preferred school if the actor has access; malformed, stale or inaccessible selections are rejected, not silently replaced.
- MCP: use the same request context as REST. Delete the implicit first-school read fallback only after compatibility and rollout gates below; never infer a school from a record supplied by an AI client. School-bound reads and writes then use the same school resolution rules. Preserve distinct OAuth/Sanctum scopes and module capabilities, with an independent explicit method for consolidated reports.
- Public: resolve school through an intentionally configured public route/domain or a validated public enrollment selection. If a multi-school installation cannot resolve a unique intended school, ask for selection or return a defined error. Do not trust an arbitrary caller-supplied school ID, brand, or host header alone.
- Queues, retries, schedules and commands: no implicit current Auth user or first-school default for tenant tasks. Establish a school context from validated, persisted job inputs; allow global jobs only when their purpose is explicitly named and authorized.

Keep a compatibility facade initially, but converge on an operation context that is not a mutable global singleton. Scoped services must not cache one school's model and reuse it after a switch. Reuse existing membership and policy primitives; do not weaken role, scope, or license requirements.

### 2. Establish setting ownership before migration

Create a reviewed setting catalog: key or field, owning scope, default origin, authorized writers, readers, sensitivity, whether it affects a published record, cache invalidation, and migration mapping. The examples below are proposed classifications, not a claim that every field has already been audited.

| Proposed owner | Candidate settings | Required semantics |
| --- | --- | --- |
| Installation | Host setup; deployment-wide queue/storage configuration; API and MCP master kill switches; installed extensions; system observability; integration credentials that are genuinely installation-wide | Accessible only through authorized platform configuration. School-level enablement can narrow—but cannot override—an installation-wide denial. Never copy secrets into school settings by default. |
| School | Academic calendar and official period; enrollment windows, curriculum/grade-release rules, assessment and finance policy, institutional document branding, public enrollment switches, school-specific feature configuration | Explicit school resolution. Distinct schools may have genuinely different values. Do not inherit another school's live row. A default must be identified as an installation template or an immutable baseline, not incidental data. |
| User or user-school preference | Selected school and display/navigation preferences; selected historical period for browsing | User preference does not change a school's authoritative current academic period, billing calculation, or workflow transition. Scope per-school display preferences where needed. |
| Record snapshot | Enrollment policy revisions, published/released grades, issued documents, assessed financial figures and other historically meaningful inputs | Use the recorded governing configuration/version, not mutable current settings, for replay, display, verification and retries. |

Some existing settings (currency, branding, provider configuration, authentication, public API visibility, student self-service and module controls) are ambiguous and must be classified with school operators, accounting, security, and extension maintainers. A setting currently global must not become school-local simply because the selected user belongs to a school. Avoid changing currency or existing balances as an incidental configuration migration.

Separate APIs/services for authoritative school settings, installation settings, and presentation preferences. Retain compatibility adapters only when a caller's intent is unambiguous and logged. Never silently derive operational period from Auth preferences for a mutation or asynchronous replay. Distinguish a chosen report filter from authoritative school period.

Explicitly namespace setting/cache keys by scope and school where appropriate; invalidate only the affected scope (and dependent derived keys); preserve a known global key for genuinely global settings. Prefer scope-aware storage with database invariants, using the StudentConfigurationService pattern as a starting point—not a blind copy of all data into general_settings.

### 3. Enforce the boundary in domain services and data paths

- Require an operation context in school-bound services, controllers, FormRequests and command/job handlers. Use actor identity and action policy independently.
- Classify model ownership, including genuinely installation-wide tables and legitimate historical rows. For school-owned models, audit every withoutSchoolScope, raw query, custom join, eager-loaded relation, report, search index, cache key, media path, signed URL and extension integration. Explicit bypasses should be narrowly scoped and justified.
- Reject cross-school foreign-record references even when identifiers can collide. Add school-aware database constraints for relationships and uniqueness where feasible after inventory and data repair. Do not add a blanket non-null requirement until legacy/global rows are classified.
- A privileged actor with access to multiple schools still acts in a selected school for ordinary actions. Multi-school read access is an explicit capability, not a fallback from missing context. Do not run school mutations through an installation scope.
- New asynchronous tasks carry immutable target school and record IDs, the relevant operation/action and snapshot identifier; record actor/authority for audit when relevant. Re-resolve and check school ownership at execution. Document which tasks recheck live actor permissions and which are authorized continuations of committed business events. If context or records are missing, fail/reconcile explicitly rather than falling back to global data.
- Reset and restore request/job state at boundaries and on failure, including Auth guard/user, tenant selection, feature and settings caches. Exercise two different school jobs on the same worker in sequence. Do not carry model objects with unsafely restored relationships or request objects between units of work.

Extension interfaces need the same context rules. Document a migration contract for extensions that currently infer context or use unscoped queries. Do not change licensed consolidated reporting scope or extension activation semantics without separate review.

## Migration and deployment plan (future implementation PRs)

1. **Inventory and proof.** Produce a read-only report of setting consumers and owner classifications, table ownership, orphan/ambiguous school links, duplicate scope rows, active client defaults, unscoped queries and queue payload versions. Redact personal data and credentials in diagnostics. Include migration source and target counts, null handling and a reviewer-approved per-school mapping.
2. **Prove the new contract.** Add tests for two schools with deliberately conflicting settings, same or similar business identifiers and asynchronous work. Define and approve protected failure behavior before switching any reader/writer. Expose diagnostics without changing existing reads.
3. **Add compatible storage.** In an isolated migration PR, add scope-specific storage/indexes and constraints additively. Preserve existing setting row IDs and history until callers are migrated. A nullable school_id foreign key by itself does not establish one configuration per scope; use a unique scope key or a reviewed equivalent enforced on supported databases. Don't rely on ordinary nullable uniqueness to limit installation rows to one.
4. **Backfill only reviewed data.** For an existing single-school installation, seed the recognized school scope with the approved school-owned configuration and preserve global settings. For multi-school installations, identify each school's actual values or require operator confirmation; never use first-row order as a mapping rule. Do not duplicate secrets or overwrite distinct settings. No correctness-critical field is allowed to fall back to an unrelated live school. Make the migration restartable/idempotent and produce per-scope verification results.
5. **Migrate readers and writers separately.** Introduce explicit settings APIs/services and compatible old adapters; compare old/new resolutions in shadow mode where possible without recording sensitive values. Publish deprecation behavior for REST, MCP, extension and mobile clients. For writes, ensure one authoritative owner at each stage; if a temporary dual-write is unavoidable, make it transactional, monitored, and explicitly bounded.
6. **Transition background work.** Version queued payloads and finish or safely migrate outstanding jobs from earlier releases. Establish an explicit compatibility path or quarantine for old jobs lacking school context. Drain enrollment and billing writers if a migration requires exclusive data changes; exercise backup restore before any such production maintenance.
7. **Roll out and remove implicit fallback.** Enable the strict path first in staging, then for an opt-in school or deployment. Require explicit selection for ambiguous multi-school context. Preserve ordinary one-school primary-school clients without requiring an unnecessary header. Remove legacy fallback and storage only after telemetry, tests, operator review, documented client migration and a separate rollback plan.

For both single-school and multi-school installations, rollback must preserve changes made after cutover. Before the first write on the new ownership model, decide how the old release will read or reconcile those writes if rolled back. Prefer backing out a feature switch before irreversible schema changes; rehearse a restore using a copy of real schema/data shapes (with protected data handled appropriately). Never restore an older backup over new financial or enrollment records without a reviewed recovery procedure.

## Acceptance and rollout gates

No phase may claim multi-school correctness merely because an endpoint returns 200 or a model has school_id. Before switching an operation, prove its selected school, settings ownership, authorization, and side effects.

| Test or proof | Acceptance |
| --- | --- |
| Request matrix: guest, faculty, student, school admin, multi-school admin, platform developer/super admin | Authorized selection succeeds; inaccessible/missing/ambiguous selections fail with the documented semantics. Authentication, token abilities, resource permissions and school membership remain independent. |
| Web & API precedence | Session/preference, primary school and explicit header behavior is deterministic; invalid headers and stale membership fail closed; ordinary scope does not become global due to route binding order. |
| MCP matrix | Visible and hidden primitives obey the caller's scope. Single-school compatibility remains. Ambiguous multi-school requests do not default to first-school data after strict rollout. Consolidated reports require an explicit authorized school set. |
| Model/reference matrix | Tests use two schools with colliding business codes/identifiers and cross-school linked records; list, lookup, create, update, delete, export, media, cache and search cannot mix schools. |
| Configuration matrix | Two schools with distinct semesters, calendar dates, grade rules, fees and branding get distinct correct results; a user's browsing term never changes an authoritative mutation. Global master denial wins over school enablement. Installation-only settings do not leak through public/school responses. |
| Long-running process test | Process school A, an exception, then school B on the same reusable worker/request runtime; settings, context, actor and derived feature/cache state do not bleed across. Old payloads without school are safely handled; retries remain tied to the intended record. |
| Migration and compatibility | Fresh, legacy single-school, existing multi-school, soft-deleted, duplicate and incomplete fixture scenarios; dry-run and repeated migration have stable outcomes. Validate actual supported PostgreSQL and SQLite paths; rehearse backup/restore and rollback with outstanding jobs. |
| Release proof | All relevant Pest/extension suites, static/security/build checks, smoke tests and operator data-validation checklist pass on the exact release commit. No unresolved ambiguous mappings or unreviewed defaults. |

Add focused tests in existing security, API, MCP, student configuration, queue and database suites; preserve existing tenancy and permission regressions. An owner should review every global bypass and every candidate school setting before acceptance.

## Alternatives considered

- Keep the existing implicit first-school, Auth/user and global-setting defaults. Lowest implementation cost, but does not establish a dependable operation boundary for distinct school configurations.
- Add a school_id filter to GeneralSetting everywhere. Attractive shortcut, but would unintentionally scope installation settings, fail on legacy rows, alter API semantics, and still conflate user preferences with authoritative business context.
- Adopt database-per-school tenancy. Much larger migration and operational cost; does not itself resolve setting ownership, multi-school reporting, authorization or background job semantics. Not justified by this proposal.

## Open decisions

- Which ambiguous setting groups are actually school-owned vs installation-owned? Which public school selection mapping and default branding are appropriate?
- Which school roles can change each setting? How should operator approval or audit requirements vary for sensitive financial/academic switches?
- Which existing integrations truly need global reporting? What should the documented error and deprecation window be for ambiguous school-bound reads?
- Which legacy data has a reliable school mapping, and which needs operator review? What job types can safely continue after actor authority changes?
- Should the final school settings schema be a distinct table, scope-keyed configurations, or another reviewed model? Select based on catalog and migration evidence, not convenience.

Resolve these before implementation. The initial follow-up should be inventory, tests and an approved settings catalog—not a production schema migration or automatic deployment.
