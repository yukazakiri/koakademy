<div align="center">

# 🎓 KoAkademy

**Test your enrollment rules before they reach students.**

KoAkademy is an open-source, self-hosted student information system for colleges and universities. It brings enrollment, classes, grades, and tuition into one application, starting with Philippine higher-education workflows.

[Website](https://koakademy.koamishin.com/) · [Try Android](#choose-your-experience) · [Run it locally](#try-koakademy-locally) · [Documentation](https://koakademy.koamishin.com/koakademy/) · [Contribute](#join-the-community)

[![CI](https://github.com/yukazakiri/koakademy/actions/workflows/ci.yml/badge.svg)](https://github.com/yukazakiri/koakademy/actions/workflows/ci.yml)
[![Latest release](https://img.shields.io/github/v/release/yukazakiri/koakademy?sort=semver)](https://github.com/yukazakiri/koakademy/releases)
[![License: AGPL-3.0-or-later](https://img.shields.io/badge/license-AGPL--3.0--or--later-0b6e4f)](LICENSE.md)
[![PHP 8.5](https://img.shields.io/badge/PHP-8.5-777bb4)](composer.json)
[![Laravel 13](https://img.shields.io/badge/Laravel-13-ff2d20)](composer.json)
[![Contributions welcome](https://img.shields.io/badge/contributions-welcome-2ea44f)](CONTRIBUTING.md)

<img src="docs/src/assets/screenshots/admin-dashboard.png" alt="KoAkademy administrator dashboard" width="100%">

</div>

> [!WARNING]
> **Beta. Use at your own risk.** KoAkademy is available to install and try. Start with test data, and review the [known audit findings](https://github.com/yukazakiri/koakademy/issues/440) before using it with real records. If something breaks or a workflow doesn’t fit your school, [open an issue](https://github.com/yukazakiri/koakademy/issues). For security concerns, follow [SECURITY.md](SECURITY.md).

## Choose your experience

| I'm here to… | Start with |
| --- | --- |
| **See what students and faculty experience** | [KoAkademy Mobile for Android](https://github.com/koamishin/koakademy-mobile/releases/latest). Choose the built-in preview campus and use the [synthetic preview accounts](https://github.com/koamishin/koakademy-mobile#preview-demo-accounts-when-not-connected-to-a-live-server); no school account or server is needed. |
| **Evaluate or host the school system** | [Installation and deployment guides](https://koakademy.koamishin.com/koakademy/self-hosting/installation/) or [run a local development instance](#try-koakademy-locally). Start with fictional data; check the available assets for your chosen server release before installing. |
| **Explore the native Windows administrative client** | [KoAkademy Desktop](https://github.com/koamishin/koakademy-desktop), with [Windows releases](https://github.com/koamishin/koakademy-desktop/releases/latest). Requires a compatible KoAkademy server and authorized account. |
| **Contribute or ask a question** | [Contributing guide](CONTRIBUTING.md), [issues](https://github.com/yukazakiri/koakademy/issues), or [discussions](https://github.com/yukazakiri/koakademy/discussions). Report security issues privately using [SECURITY.md](SECURITY.md). |

The Android preview is a local, synthetic-data experience, not a public web demo of a real school.

## What is KoAkademy?

Every school deserves tools it can understand, adapt, and operate without being locked into someone else's pricing or roadmap.

KoAkademy brings essential school workflows into one self-hosted Laravel application. It is designed for administrators, registrars, faculty, and students, while giving developers a real-world codebase to learn from and extend.

**Why build it?** The project began in 2023 as a college feasibility project in the Philippines. Its first version used vanilla PHP; it was rebuilt with Laravel in 2024. Experience with actual school operations shaped the workflows you see here — especially enrollment, registrar processes, and billing.

This is not a claim that one system already fits every institution. It is an invitation to **build more accessible, adaptable school software together**.

### What to try first

- **Simulate an enrollment rule change.** Use [Enrollment Blueprints](docs/src/content/docs/enrollment-policies/overview.mdx) to draft and simulate eligibility, documents, fees, and approval steps before activation. An in-progress enrollment keeps the policy version it started with.
- **Connect an AI client without giving it unrestricted access.** The [MCP server](docs/src/content/docs/api/mcp.mdx) exposes tools according to the caller’s role and permissions. High-impact changes require a preview and explicit confirmation.

### Roadmap: an agentic SIS

We’re starting with a Registrar Agent for questions like “Which returning students are stuck in enrollment, and what can we do next?” The goal is to pinpoint the missing document, prerequisite, or approval, show the rule or record behind each finding, and prepare follow-up tasks for staff to review before anything is written.

The companion **Enrollment Change Lab** would run the same saved test cases against the current and proposed rules, then show which eligibility, fee, or approval outcomes would change. Developers could reuse those scenarios in CI. KoAkademy’s rules would still determine outcomes, and authorized staff would decide what to approve or publish.

The Registrar Agent and Change Lab are planned. You can try Enrollment Blueprints and role-scoped MCP today.

### What you can explore

| Area | What KoAkademy includes |
| --- | --- |
| **Enrollment and admissions** | Configurable, versioned enrollment blueprints with eligibility checks, approvals, simulation, staged publication, and rollback. |
| **Academic management** | Students, faculty, courses, programs, classes, schedules, attendance, grading, and reporting. |
| **Role-focused portals** | Administrator, faculty, and student experiences for their daily tasks. |
| **Finance and billing** | Tuition assessment, payment recording, statements, receipts, and reporting. |
| **Optional modules** | Library, inventory, cashier, announcements, notification tools, student medical records, Forms, and Online Resources. |
| **Administration** | Institution branding, role-based access controls, authentication options, and operator-managed infrastructure. |

Features vary in maturity. Treat this as a **codebase to evaluate and improve**, not a fully audited school information system.

### A look inside

<table>
<tr>
<td width="50%"><img src="docs/src/assets/screenshots/enrollments.png" alt="Enrollment management and blueprint studio"><br><sub><b>Enrollment</b> — applicants, verification, and versioned admission blueprints</sub></td>
<td width="50%"><img src="docs/src/assets/screenshots/classes.png" alt="Class management and weekly schedule planner"><br><sub><b>Academics</b> — class offerings, curricula, and conflict-aware schedules</sub></td>
</tr>
<tr>
<td width="50%"><img src="docs/src/assets/screenshots/finance.png" alt="Finance desk and collection analytics"><br><sub><b>Finance</b> — tuition assessment, cashier queues, and collection tracking</sub></td>
<td width="50%"><img src="docs/src/assets/screenshots/library.png" alt="Digital library catalogue"><br><sub><b>Library</b> — physical circulation, cataloguing, and online eBooks</sub></td>
</tr>
<tr>
<td width="50%"><img src="docs/src/assets/screenshots/faculty-portal.png" alt="Faculty portal dashboard"><br><sub><b>Faculty Portal</b> — daily classes, attendance, rosters, and grading</sub></td>
<td width="50%"><img src="docs/src/assets/screenshots/student-portal.png" alt="Student portal dashboard"><br><sub><b>Student Portal</b> — schedules, academic progress, tuition, and digital ID</sub></td>
</tr>
</table>

## Try KoAkademy locally

**Curious about the project? Start here.** Local development uses SQLite and database-backed queues/sessions/cache, so you do not need PostgreSQL, Redis, object storage, or third-party API keys to get started.

**You'll need:** PHP **8.5.12+**, Composer **2**, Node.js **22.23.4+** (`26.13.0` pinned via `.node-version` and `mise.toml`), npm, and SQLite support for PHP. Don't want to install PHP 8.5 locally? Use the bundled Docker Compose / Dev Container environment in the [development guide](docs/src/content/docs/start-here/development.mdx).

```bash
# 1. Clone the repository
git clone https://github.com/yukazakiri/koakademy.git
cd koakademy

# 2. One-command setup (Linux, macOS, and Windows)
composer setup

# 3. Start the app, queue worker, log watcher, and Vite HMR
composer dev
```

Open **http://127.0.0.1:8000/setup** to initialize a local institution and create its first administrator. Use fictitious data while exploring.

If something doesn't work, check the [development guide](docs/src/content/docs/start-here/development.mdx), search [existing issues](https://github.com/yukazakiri/koakademy/issues), or open a reproducible bug report.

## Under the hood

KoAkademy is a **modular Laravel monolith**, not a collection of separately hosted microservices. The administration panel, React portals, background jobs, and optional modules share an application and authorization model.

| Layer | Technology |
| --- | --- |
| Backend | PHP 8.5, Laravel 13, Filament 5 |
| Frontend | React 19, TypeScript, Inertia v3, Vite 8 |
| Production data | PostgreSQL, Redis |
| Documents and storage | Gotenberg, local volumes or S3-compatible object storage |
| Deployment | Docker, nginx/PHP-FPM or FrankenPHP; documented Docker Swarm and Compose configurations |
| Testing and quality | Pest 5, Laravel Pint, frontend builds, GitHub Actions |

```text
app/           Laravel services, models, policies, jobs, and controllers
resources/js/  React/Inertia portals and shared UI
Modules/       Source-tree EnterpriseReporting extension
database/      Migrations, factories, and seeders
routes/        HTTP, API, and other route definitions
tests/         Automated tests
docker/        Container and runtime assets
docs/          Guides for developers, operators, and school staff
```

To go deeper, read the [architecture guide](docs/src/content/docs/start-here/architecture.mdx), [enrollment blueprint overview](docs/src/content/docs/enrollment-policies/overview.mdx), and [documented API surface](docs/src/content/docs/api/api-overview.mdx).

## Self-hosting and operations

KoAkademy aims to give institutions control of their deployment, database, backups, and upgrade schedule. **Self-hosted does not mean maintenance-free or cost-free**: hosting, storage, email, monitoring, recovery, and security remain the operator's responsibility.

The documented Linux installer provisions a **single-node Docker Swarm** setup with Caddy HTTPS, a private application service, PostgreSQL, Redis, and Gotenberg. Manual Docker Compose deployment is also documented.

**Start with an isolated staging environment and test data.** Before a live rollout, review the known risks, have the deployment independently reviewed, and test backup restoration. Review [installation instructions](docs/src/content/docs/self-hosting/installation.mdx), [deployment and backup guidance](docs/src/content/docs/self-hosting/deployment.mdx), and the [latest release artifacts](https://github.com/yukazakiri/koakademy/releases) before attempting an installation. Installer scripts require elevated host privileges: inspect any downloaded script before running it.

## Status and limitations

We would rather be transparent about what's unfinished than surprise a school or contributor later.

| Limitation | What it means today |
| --- | --- |
| **Beta quality and breaking changes** | Workflows, data models, and integrations can change. Upgrades require staging tests and backups; pre-v2 compatibility is not guaranteed. |
| **Unresolved audit findings** | [Tracked security, database, and performance issues](https://github.com/yukazakiri/koakademy/issues/440) include potentially serious risks around access control, data exposure, financial records, and migrations. Have your deployment independently reviewed before using it with real institutional data. |
| **Philippine-first workflows** | Enrollment, grading, finance, and registrar conventions were designed around Philippine institutions. Other countries and school systems will likely need changes. |
| **Limited regulatory providers** | CHED E-Form B/C is the built-in reporting provider; other jurisdictions need their own adapters. |
| **Small, evolving public API** | Only [documented endpoints](docs/src/content/docs/api/api-overview.mdx) are part of the beta contract. A general student CRUD API is not guaranteed. |
| **Optional modules require installation** | Standard extensions ship through Composer. Compatible signed runtime archives may be installed through the Marketplace when enabled; other changes need an image build. Catalog visibility alone does not install a module. |
| **No built-in high availability** | The default installer is single-node. It is not a multi-node failover solution, and recovery depends on tested backups and operator procedures. |
| **Specific toolchain** | Development requires PHP 8.5.12+ and Node.js 22.23.4+ (`26.13.0` pinned in `.node-version` / `mise.toml`), or Docker / Dev Containers. Earlier PHP versions are not supported by the declared dependency constraints. |
| **Volunteer maintenance** | Support, issue response, and releases are best-effort, without guaranteed turnaround times or an SLA. |

Check [open issues](https://github.com/yukazakiri/koakademy/issues) and [release notes](https://github.com/yukazakiri/koakademy/releases) for the latest state. If you find a vulnerability, **do not publish an exploit or sensitive data in an issue**; follow [SECURITY.md](SECURITY.md).

## Join the community

**You do not have to build a whole school feature to make a difference.** A clear bug report, a failing test, a corrected setup step, or a more accessible UI can help the next developer — and, eventually, the schools that depend on this kind of software.

Good places to start:

- **Try the local setup** and tell us what was confusing.
- **Improve tests and fix bugs**, especially in authorization, data integrity, and enrollment workflows.
- **Polish the interface**, documentation, accessibility, or developer experience.
- **Help make the platform adaptable** to more schools, languages, and regulatory requirements.

Before a substantial change, read [CONTRIBUTING.md](CONTRIBUTING.md), check [issues](https://github.com/yukazakiri/koakademy/issues), and discuss your approach with the maintainers. Please use synthetic data in tests and bug reports.

A useful local validation starting point:

```bash
vendor/bin/pint --test
php artisan test --parallel --compact
npm run build
npm run docs:check
```

Thank you for considering a contribution. **One thoughtful improvement at a time is how this project gets better.** 💚

## Documentation and help

| Looking for... | Start here |
| --- | --- |
| Local setup and code conventions | [Development guide](docs/src/content/docs/start-here/development.mdx) |
| Contribution workflow and checks | [Contributing](CONTRIBUTING.md) |
| Application architecture | [Architecture](docs/src/content/docs/start-here/architecture.mdx) |
| Server setup, backups, and upgrades | [Installation](docs/src/content/docs/self-hosting/installation.mdx) · [Deployment](docs/src/content/docs/self-hosting/deployment.mdx) |
| Enrollment rules | [Enrollment blueprints](docs/src/content/docs/enrollment-policies/overview.mdx) |
| Supported integrations | [API overview](docs/src/content/docs/api/api-overview.mdx) |
| Responsible vulnerability reports | [Security policy](SECURITY.md) |

## License

KoAkademy is released under the **[GNU Affero General Public License v3.0 or later](LICENSE.md)** (AGPL-3.0-or-later).

You may study, use, modify, and share the project under the license's terms. If you operate a modified version over a network, the AGPL includes obligations to offer the corresponding source code to its users. Read the [full license](LICENSE.md) for details.

---

<div align="center">

**Built for schools. Open to developers. Better with a community.**

If KoAkademy sparks an idea, try it locally, open an issue, or contribute a pull request. If you'd like to support its visibility, consider starring the repository. ⭐

</div>
