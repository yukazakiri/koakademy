import { existsSync, readdirSync, readFileSync } from "node:fs";
import { join, sep } from "node:path";
import { fileURLToPath } from "node:url";

// Resolve links as a browser does on GitHub Pages: each docs route ends in /.
const dist = fileURLToPath(new URL("../dist/", import.meta.url));
const origin = new URL(process.env.KOAKADEMY_DOCS_SITE || "https://yukazakiri.github.io").origin;
const base = "/koakademy/";
const pages = new Map();
for (const file of readdirSync(dist, { recursive: true })) {
    if (file !== "index.html" && !file.endsWith(sep + "index.html")) continue;
    const route = base + file.split(sep).join("/").slice(0, -"index.html".length);
    pages.set(route, readFileSync(join(dist, file), "utf8"));
}
if (!pages.has(base)) throw new Error("Build the docs before checking links.");

const ids = new Map(
    Array.from(pages, ([route, html]) => [
        route,
        new Set(Array.from(html.matchAll(/\sid="([^"]+)"/g), ([, id]) => id)),
    ]),
);
const problems = new Set();
for (const [route, html] of pages) {
    // Starlight renders the frontmatter title as the page's primary heading.
    // Code examples are HTML-escaped; additional literal H1s indicate an
    // author-provided duplicate or an invalid page heading hierarchy.
    const primaryHeadings = Array.from(html.matchAll(/<h1\b[^>]*>/gi)).length;
    if (primaryHeadings !== 1) {
        problems.add(route + " must render exactly one H1 (found " + primaryHeadings + ")");
    }
    for (const [, href] of html.matchAll(/<a\b[^>]*\shref="([^"]+)"/g)) {
        const destination = new URL(href, origin + route);
        if (destination.origin !== origin) continue;
        const path = destination.pathname;
        const targetRoute = path.endsWith("/index.html") ? path.slice(0, -"index.html".length) : path.endsWith("/") ? path : path + "/";
        const targetIds = ids.get(targetRoute);
        if (!targetIds) {
            // A link can also point directly to a built asset.
            if (!path.startsWith(base) || !existsSync(join(dist, path.slice(base.length)))) {
                problems.add(route + " links to missing path: " + href);
            }
        } else if (destination.hash && !targetIds.has(decodeURIComponent(destination.hash.slice(1)))) {
            problems.add(route + " links to missing section: " + href);
        }
    }
}

if (problems.size > 0) {
    console.error([...problems].join("\n"));
    process.exitCode = 1;
} else {
    console.log("Internal links passed for " + pages.size + " built docs pages.");
}
