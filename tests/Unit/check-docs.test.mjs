import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { mkdtempSync, mkdirSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { test } from "node:test";

const checker = fileURLToPath(new URL("../../scripts/check-docs.mjs", import.meta.url));

function runFixture(page) {
    const root = mkdtempSync(path.join(tmpdir(), "koa-docs-check-"));
    function write(relative, content) {
        const file = path.join(root, relative);
        mkdirSync(path.dirname(file), { recursive: true });
        writeFileSync(file, content);
    }

    try {
        for (const name of ["README.md", "CONTRIBUTING.md", "SECURITY.md", "CHANGELOG.md"]) {
            write(name, "");
        }
        write("composer.json", JSON.stringify({ require: {} }));
        write("docs/src/content/docs/maintainers/module-ownership.mdx", "");
        write("docs/src/content/docs/api/overview.mdx",
            "GET /api/v1/public/settings\nGET /api/settings\nPOST /api/students/verify");
        write("docs/src/content/docs/self-hosting/installation.mdx", "## Install");
        write("docs/src/content/docs/features/index.mdx", "# Features");
        write("docs/src/content/docs/index.mdx", page);
        return spawnSync(process.execPath, [checker], { cwd: root, encoding: "utf8" });
    } finally {
        rmSync(root, { recursive: true, force: true });
    }
}

test("canonical links resolve from page files, without a sidebar or build", () => {
    const result = runFixture([
        "---",
        "title: Home",
        "hero:",
        "  actions:",
        "    - link: /koakademy/self-hosting/installation/",
        "---",
        "[home](/koakademy/) [home without slash](/koakademy)",
        "[directory index](/koakademy/features)",
        '[install](</koakademy/self-hosting/installation/?version=stable#heading> "Title")',
        "[install reference]: /koakademy/self-hosting/installation/#install",
        '<LinkCard href="/koakademy/api/overview/" />',
        "[asset](/koakademy/source-version.json)",
        "![image](/koakademy/images/example.png)",
        "[external](https://example.com/koakademy/unknown/)",
        "[nearby base](/koakademy-demo/unrelated/)",
        "`[inline example](/koakademy/no-inline-page/)`",
        "<!-- [comment](/koakademy/no-comment-page/) -->",
        "```md",
        "[fenced example](/koakademy/no-fenced-page/)",
        "```",
        "~~~md",
        '<LinkCard href="/koakademy/no-card-example/" />',
        "~~~",
    ].join("\n"));

    assert.equal(result.status, 0, result.stderr);
});

test("missing canonical targets fail with source file and URL", () => {
    const result = runFixture([
        "---",
        "title: Home",
        "hero:",
        "  actions:",
        '    - link: "/koakademy/missing-action/"',
        "---",
        "[missing](/koakademy/missing-page/#anything)",
        "[missing reference]: /koakademy/missing-reference/",
        '<LinkCard href="/koakademy/missing-card/" />',
    ].join("\n"));

    assert.equal(result.status, 1, result.stdout);
    for (const slug of ["missing-action", "missing-page", "missing-reference", "missing-card"]) {
        assert.match(result.stderr, new RegExp(
            `docs/src/content/docs/index\\.mdx:\\d+ links to missing published documentation page /koakademy/${slug}/`,
        ));
    }
});
