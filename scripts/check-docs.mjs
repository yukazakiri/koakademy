#!/usr/bin/env node

import { access, readdir, readFile } from "node:fs/promises";
import path from "node:path";
import process from "node:process";

function validateYamlBlock(yamlText) {
    const documents = yamlText.split(/^---\s*$/m);
    for (const doc of documents) {
        const scopes = new Map();
        const lines = doc.split(/\r?\n/);
        for (let i = 0; i < lines.length; i++) {
            const rawLine = lines[i];
            if (/^\s*(?:#.*)?$/.test(rawLine)) continue;
            if (/^\t/.test(rawLine)) {
                throw new Error(`Tab indentation is not allowed in YAML (line ${i + 1})`);
            }
            const indentMatch = rawLine.match(/^( *)/);
            const indent = indentMatch ? indentMatch[1].length : 0;
            const trimmed = rawLine.trim();

            for (const level of [...scopes.keys()]) {
                if (level > indent) {
                    scopes.delete(level);
                }
            }

            if (trimmed.startsWith("- ")) {
                for (const level of [...scopes.keys()]) {
                    if (level >= indent) {
                        scopes.delete(level);
                    }
                }
                continue;
            }

            const keyMatch = trimmed.match(/^([A-Za-z0-9_.-]+|"[^"]+"|'[^']+')\s*:(?:\s+.*)?$/);
            if (keyMatch) {
                const key = keyMatch[1];
                let keysAtIndent = scopes.get(indent);
                if (!keysAtIndent) {
                    keysAtIndent = new Set();
                    scopes.set(indent, keysAtIndent);
                }
                if (keysAtIndent.has(key)) {
                    throw new Error(`Duplicate YAML key '${key}' at line ${i + 1}`);
                }
                keysAtIndent.add(key);
            }
        }
    }
}

const root = process.cwd();
const rootDocuments = [
    "README.md",
    "CONTRIBUTING.md",
    "SECURITY.md",
    "CHANGELOG.md",
];

async function contentFiles(directory) {
    const entries = await readdir(directory, { withFileTypes: true });
    const files = [];

    for (const entry of entries) {
        const entryPath = path.join(directory, entry.name);

        if (entry.isDirectory()) {
            files.push(...await contentFiles(entryPath));
        } else if (/\.mdx?$/.test(entry.name)) {
            files.push(entryPath);
        }
    }

    return files;
}

const docsDirectory = path.join(root, "docs/src/content/docs");
const docsFiles = await contentFiles(docsDirectory);
const files = [
    ...rootDocuments.map((file) => path.join(root, file)),
    ...docsFiles,
];
const errors = [];

// The current Starlight collection uses file-based page routes. Resolve
// directory index pages and the docs homepage without needing an Astro build
// or the sidebar configuration. Asset URLs and generated-page fragments
// require rendered-site validation rather than this source check.
const publishedPages = new Set(docsFiles.map((file) => {
    const slug = path.relative(docsDirectory, file).split(path.sep).join("/")
        .replace(/\.mdx?$/, "").replace(/(?:^|\/)index$/, "");
    return slug ? `/koakademy/${slug}` : "/koakademy";
}));

function withoutCodeExamples(content) {
    let fence = "";
    return content.replace(/<!--[^]*?-->/g, (comment) => comment.replace(/[^\r\n]/g, " "))
        .split("\n").map((line) => {
            const marker = line.match(/^\s*(`{3,}|~{3,})(.*)$/);
            if (fence) {
                if (marker && marker[1][0] === fence[0] && marker[1].length >= fence.length &&
                    marker[2].trim() === "") {
                    fence = "";
                }
                return "";
            }
            if (marker) {
                fence = marker[1];
                return "";
            }
            // Inline code is also an example, not a published link.
            return line.replace(/(`+)[^\r\n]*?\1(?!`)/g, (code) => " ".repeat(code.length));
        }).join("\n");
}

function canonicalPageTargets(content) {
    const prose = withoutCodeExamples(content);
    const matches = [];
    // Ordinary Markdown links, reference definitions, and literal HTML/MDX
    // href attributes. Match only canonical root-relative URLs, not external
    // URLs, code samples, images, or dynamically evaluated MDX expressions.
    const patterns = [
        /(?<!!)\[[^\]\r\n]*\]\(\s*<?(\/koakademy(?=\/|[?#>\s)]|$)[^>\s)]*)/g,
        /^[ \t]*\[[^\]\r\n]+\]:[ \t]*<?(\/koakademy(?=\/|[?#>\s]|$)[^>\s]*)/gm,
        /\bhref\s*=\s*["'](\/koakademy(?=\/|[?#"']|$)[^"'\s]*)["']/g,
    ];
    for (const pattern of patterns) {
        for (const match of prose.matchAll(pattern)) {
            matches.push({ target: match[1], line: prose.slice(0, match.index).split("\n").length });
        }
    }
    // Starlight splash-page actions carry URL values in YAML frontmatter.
    const frontmatter = prose.match(/^---\r?\n([\s\S]*?)\r?\n---(?:\r?\n|$)/);
    if (frontmatter) {
        for (const match of frontmatter[0].matchAll(/^[ \t]*(?:-[ \t]+)?link:[ \t]*["']?(\/koakademy(?=\/|[?#"'\s]|$)[^"'\s]*)/gm)) {
            matches.push({ target: match[1], line: frontmatter[0].slice(0, match.index).split("\n").length });
        }
    }
    return matches;
}

function publishedPagePath(target) {
    // Keep queries and fragments out of the source-path test. A heading ID
    // can be generated by Starlight or explicitly supplied in MDX.
    const page = target.split(/[?#]/, 1)[0].replace(/\/$/, "");
    // Do not mistake static assets for file-based documentation pages.
    if (/\.[^/]+$/.test(page) && !/\.mdx?$/.test(page)) return null;
    return page;
}

for (const file of files) {
    let content;

    try {
        content = await readFile(file, "utf8");
    } catch {
        errors.push(`${path.relative(root, file)} is missing`);
        continue;
    }

    for (const { target, line } of canonicalPageTargets(content)) {
        const page = publishedPagePath(target);
        if (page && !publishedPages.has(page)) {
            errors.push(`${path.relative(root, file)}:${line} links to missing published documentation page ${target}`);
        }
    }

    for (const match of content.matchAll(/(?<!!)\[[^\]]*\]\(([^)]+)\)/g)) {
        const rawTarget = match[1].trim().replace(/^<|>$/g, "");

        if (/^(?:https?:|mailto:|#|\/)/.test(rawTarget)) {
            continue;
        }

        const localTarget = rawTarget.split("#", 1)[0].split("?", 1)[0];

        if (!/\.mdx?$/.test(localTarget)) {
            continue;
        }

        try {
            await access(path.resolve(path.dirname(file), localTarget));
        } catch {
            errors.push(`${path.relative(root, file)} links to missing ${rawTarget}`);
        }
    }
}

// Keep the authoritative package inventory aligned with the host manifest.
const composer = JSON.parse(await readFile(path.join(root, "composer.json"), "utf8"));
const packageInventory = await readFile(path.join(root, "docs/src/content/docs/maintainers/module-ownership.mdx"), "utf8");
const documentedPackages = new Map();
for (const [, name, constraint] of packageInventory.matchAll(/^\|[^|]+\|\s*`(koakademy\/[^\x60]+)`\s*\|\s*`([^\x60]+)`\s*\|/gm)) {
    if (documentedPackages.has(name)) {
        errors.push(`Duplicate package in module ownership inventory: ${name}`);
    }
    documentedPackages.set(name, constraint);
}
const requiredPackages = new Map(Object.entries(composer.require).filter(([name]) => name.startsWith("koakademy/")));
for (const [name, constraint] of requiredPackages) {
    if (documentedPackages.get(name) !== constraint) {
        errors.push(`Module ownership inventory must list ${name} with constraint ${constraint}`);
    }
}
for (const name of documentedPackages.keys()) {
    if (!requiredPackages.has(name)) {
        errors.push(`Module ownership inventory lists a package not required by composer.json: ${name}`);
    }
}

const apiDirectory = path.join(root, "docs/src/content/docs/api");
const apiContent = (await contentFiles(apiDirectory))
    .map(async (file) => readFile(file, "utf8"))
    .map((promise) => promise);
const combinedApi = (await Promise.all(apiContent)).join("\n");

for (const endpoint of ["GET /api/v1/public/settings", "GET /api/settings", "POST /api/students/verify"]) {
    if (!combinedApi.includes(endpoint)) {
        errors.push(`API documentation is missing verified endpoint: ${endpoint}`);
    }
}

for (const fictional of ["GET /api/students ", "POST /api/students ", "PUT /api/students/", "DELETE /api/students/"]) {
    if (combinedApi.includes(fictional)) {
        errors.push(`API documentation contains unsupported student CRUD: ${fictional.trim()}`);
    }
}

const selfHostingDirectory = path.join(root, "docs/src/content/docs/self-hosting");
const selfHostingFiles = await contentFiles(selfHostingDirectory);
const guidesRequiringScheduler = new Set([
    "docker-compose.mdx",
    "dokploy.mdx",
    "coolify.mdx",
    "docker-swarm.mdx",
    "kubernetes.mdx",
    "openshift.mdx",
]);

for (const file of selfHostingFiles) {
    const relativeFile = path.relative(root, file);
    const baseName = path.basename(file);
    const content = await readFile(file, "utf8");

    // Check for unbalanced or nested fenced code blocks.
    let inFence = false;
    let fenceMarker = "";
    const lines = content.split(/\r?\n/);
    for (let i = 0; i < lines.length; i++) {
        const line = lines[i].trim();
        const match = line.match(/^(`{3,}|~{3,})(.*)$/);
        if (!match) continue;
        const marker = match[1];
        const info = match[2].trim();
        if (!inFence) {
            inFence = true;
            fenceMarker = marker[0].repeat(marker.length);
        } else if (marker === fenceMarker && info === "") {
            inFence = false;
            fenceMarker = "";
        } else if (marker === fenceMarker && info !== "") {
            errors.push(`${relativeFile}:${i + 1} has a nested or unclosed code fence (${line})`);
        }
    }
    if (inFence) {
        errors.push(`${relativeFile} has an unclosed code fence at EOF`);
    }

    // Check for image repository typos or non-FrankenPHP production tags.
    if (content.includes("yukazaki/koakademy")) {
        errors.push(`${relativeFile} contains typo 'yukazaki/koakademy' (expected 'yukazakiri/koakademy')`);
    }
    if (/ghcr\.io\/yukazakiri\/koakademy:(?:latest|v\d+\.\d+\.\d+)(?!-franken)\b/.test(content)) {
        errors.push(`${relativeFile} references a non-FrankenPHP image tag without '-franken'`);
    }
    if (content.includes("/var/lib/postgresql/data")) {
        errors.push(`${relativeFile} mounts PostgreSQL 18 at '/var/lib/postgresql/data' instead of '/var/lib/postgresql'`);
    }

    const hasScheduler =
        /CONTAINER_MODE:\s*"?scheduler"?/.test(content) ||
        /name:\s*CONTAINER_MODE[\s\S]{0,80}?value:\s*"?scheduler"?/.test(content);
    if (guidesRequiringScheduler.has(baseName) && !hasScheduler) {
        errors.push(`${relativeFile} is missing a scheduler service/deployment (CONTAINER_MODE: scheduler)`);
    }

    // Parse every YAML fence to catch syntax errors and duplicate keys.
    for (const yamlMatch of content.matchAll(/```yaml\r?\n([\s\S]*?)```/g)) {
        try {
            validateYamlBlock(yamlMatch[1]);
        } catch (error) {
            errors.push(`${relativeFile} contains invalid YAML: ${error.message}`);
        }
    }
}

if (errors.length > 0) {
    console.error(`Documentation validation failed:\n${errors.map((error) => `- ${error}`).join("\n")}`);
    process.exitCode = 1;
} else {
    console.log(`Documentation validation passed for ${files.length} files.`);
}
