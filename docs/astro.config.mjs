import starlight from "@astrojs/starlight";
import { defineConfig } from "astro/config";

export default defineConfig({
    // The standalone marketing website can build the same docs at its own origin.
    site: process.env.KOAKADEMY_DOCS_SITE || "https://yukazakiri.github.io",
    base: "/koakademy",
    integrations: [
        starlight({
            title: "KoAkademy",
            description: "Developer, operator, and user documentation for KoAkademy.",
            favicon: "/favicon.ico",
            logo: {
                src: "./public/logo.png",
                alt: "KoAkademy",
            },
            head: [
                { tag: "link", attrs: { rel: "icon", href: "/koakademy/favicon.ico", sizes: "any" } },
                { tag: "link", attrs: { rel: "icon", href: "/koakademy/favicon.svg", type: "image/svg+xml" } },
                { tag: "link", attrs: { rel: "icon", href: "/koakademy/favicon-96x96.png", type: "image/png", sizes: "96x96" } },
                { tag: "link", attrs: { rel: "apple-touch-icon", href: "/koakademy/favicon-96x96.png" } },
            ],
            lastUpdated: true,
            editLink: {
                baseUrl: "https://github.com/yukazakiri/koakademy/edit/master/docs/",
            },
            tableOfContents: { minHeadingLevel: 2, maxHeadingLevel: 3 },
            customCss: ["./src/styles/custom.css"],
            social: [{ icon: "github", label: "GitHub", href: "https://github.com/yukazakiri/koakademy" }],
            sidebar: [
                { label: "Getting started", collapsed: false, items: [
                    { slug: "start-here/introduction", label: "Choose a guide" },
                    { slug: "features", label: "What KoAkademy does" },
                    { slug: "start-here/first-school", label: "Set up your first school" },
                ] },
                { label: "User guides", collapsed: true, items: [
                    { slug: "user-guide/introduction", label: "Start using KoAkademy" },
                    { label: "User portals", collapsed: true, items: [
                        { slug: "user-guide/admin-portal", label: "Administrators and staff" },
                        { slug: "user-guide/faculty-portal", label: "Teachers" },
                        { slug: "user-guide/student-portal", label: "Students" },
                    ] },
                ] },
                { label: "School operations", collapsed: true, items: [
                    { label: "Daily operations", collapsed: true, items: [
                        { slug: "features/student-information-system", label: "Student records" },
                        { slug: "features/enrollment-management", label: "Process an enrollment" },
                        { slug: "features/academics-scheduling", label: "Classes and schedules" },
                        { slug: "features/grading-transcripts", label: "Grades and transcripts" },
                        { slug: "features/finance-cashiering", label: "Tuition and payments" },
                    ] },
                    { label: "School setup", collapsed: true, items: [
                        { slug: "user-guide/features-overview", label: "Feature access" },
                        { slug: "user-guide/color-themes", label: "Change appearance" },
                        { slug: "features/portals-workspaces", label: "Compare portals" },
                    ] },
                ] },
                { label: "Modules and extensions", collapsed: true, items: [
                    { slug: "user-guide/modules", label: "Use optional modules" },
                    { slug: "features/bundled-modules", label: "Module catalogue" },
                    { slug: "maintainers/create-module", label: "Create a module" },
                    { slug: "maintainers/module-registry", label: "Module registry" },
                    { slug: "maintainers/module-ownership", label: "Package inventory and ownership" },
                ] },
                { label: "Enrollment rules", collapsed: true, items: [
                    { slug: "enrollment-policies/overview", label: "How blueprints work" },
                    { slug: "enrollment-policies/quick-start", label: "Set up your first blueprint" },
                    { slug: "enrollment-policies/scopes-inheritance", label: "Choose who a rule applies to" },
                    { slug: "enrollment-policies/availability-eligibility-documents", label: "Eligibility and documents" },
                    { slug: "enrollment-policies/subjects-classes-tuition", label: "Subjects, classes, and tuition" },
                    { slug: "enrollment-policies/approvals-notifications", label: "Approvals and notifications" },
                    { slug: "enrollment-policies/simulation-publication", label: "Simulate and publish a policy" },
                    { slug: "enrollment-policies/troubleshooting-deployment", label: "Troubleshoot a rollout" },
                ] },
                { label: "Self-hosting", collapsed: true, items: [
                    { slug: "self-hosting/installation", label: "Install on a Linux server" },
                    { label: "Deployment platforms", collapsed: true, items: [
                        { slug: "self-hosting/docker-compose", label: "Docker Compose" },
                        { slug: "self-hosting/docker-swarm", label: "Docker Swarm" },
                        { slug: "self-hosting/dokploy", label: "Dokploy" },
                        { slug: "self-hosting/openship", label: "OpenShip" },
                        { slug: "self-hosting/coolify", label: "Coolify" },
                        { slug: "self-hosting/kubernetes", label: "Kubernetes" },
                        { slug: "self-hosting/openshift", label: "OpenShift" },
                    ] },
                    { label: "Operating KoAkademy", collapsed: true, items: [
                        { slug: "self-hosting/configuration", label: "Configure your instance" },
                        { slug: "self-hosting/deployment", label: "Deploy and upgrade" },
                        { slug: "self-hosting/backup-recovery", label: "Back up and restore" },
                        { slug: "self-hosting/troubleshooting", label: "Troubleshoot a deployment" },
                        { slug: "self-hosting/faq", label: "Self-hosting FAQ" },
                    ] },
                ] },
                { label: "Development", collapsed: true, items: [
                    { slug: "start-here/development", label: "Run KoAkademy locally" },
                    { label: "Architecture", collapsed: true, items: [
                        { slug: "start-here/architecture", label: "Architecture overview" },
                        { slug: "system/architecture-domain", label: "Schools and data boundaries" },
                        { slug: "system/auth-authorization", label: "Authentication and permissions" },
                        { slug: "system/frontend", label: "Frontend" },
                        { slug: "system/enrollment-engine", label: "Enrollment engine" },
                        { slug: "system/modules-flags", label: "Modules and feature flags" },
                        { slug: "system/queues-pdf", label: "Queues and PDFs" },
                        { slug: "system/observability", label: "Logs and monitoring" },
                    ] },
                    { label: "Build extensions", collapsed: true, items: [
                        { slug: "development/enrollment-policy-extensions", label: "Extend enrollment rules" },
                        { slug: "development/regulatory-report-providers", label: "Regulatory report providers" },
                        { slug: "development/authority-code-imports", label: "Authority code imports" },
                        { slug: "development/enterprise-extensions", label: "Enterprise extensions" },
                    ] },
                ] },
                { label: "API and integrations", collapsed: true, items: [
                    { slug: "api/api-overview", label: "API overview" },
                    { slug: "api/admin-enrollment-api", label: "Enrollment and documents API" },
                    { slug: "api/developer-api", label: "Settings API" },
                    { slug: "api/student-verification-api", label: "Student verification API" },
                    { slug: "api/mcp-client-setup", label: "Connect an MCP client" },
                    { slug: "api/mcp", label: "MCP reference" },
                    { slug: "features/ai-mcp", label: "MCP for school teams" },
                ] },
                { label: "Project and contributing", collapsed: true, items: [
                    { slug: "start-here/contributing", label: "Contribute a change" },
                    { slug: "maintainers/ci", label: "Continuous integration" },
                    { slug: "maintainers/releases", label: "Release a version" },
                    { slug: "maintainers/automation", label: "Repository automation" },
                    { slug: "maintainers/documentation", label: "Maintain the docs" },
                    { slug: "maintainers/oss-documentation", label: "Open-source documentation" },
                    { slug: "maintainers/oss-hardening", label: "Release readiness and hardening" },
                ] },
            ],
            expressiveCode: {
                themes: ["github-dark"],
                styleOverrides: {
                    borderRadius: "0.5rem",
                },
            },
        }),
    ],
});
