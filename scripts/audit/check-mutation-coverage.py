#!/usr/bin/env python3
"""Inventory potential Eloquent event bypasses; block increases over reviewed baseline."""
import argparse
import collections
import json
import pathlib
import re
import sys

ROOT = pathlib.Path(__file__).resolve().parents[2]
BASELINE = ROOT / "scripts/audit/mutation-baseline.json"
# Candidates, not proof: a collection insert or audited bulk path may match.
DIRECT = re.compile(
    r"(?:->|::)\s*(insert(?:OrIgnore|GetId|Using)?|upsert|updateOrInsert|"
    r"saveQuietly|updateQuietly|deleteQuietly|forceDeleteQuietly|restoreQuietly|"
    r"createQuietly|withoutEvents|truncate|increment(?:Each)?|decrement(?:Each)?)\s*\("
    r"|\bDB\s*::\s*(insert|update|delete|statement|unprepared|affectingStatement)\s*\("
    , re.I
)
BUILDER = re.compile(
    r"(?:\bDB\s*::\s*table\s*\(|::\s*query\s*\(|::\s*where\w*\s*\()"
    r"[^;]*?->\s*(update|delete|forceDelete|restore)\s*\(", re.I
)
# Replace comments/quoted literals with spaces while preserving offsets and lines.
NON_CODE = re.compile(r"/\*.*?\*/|//[^\n]*|(?<!\w)#[^\[\n][^\n]*|'(?:\\.|[^'\\])*'|\"(?:\\.|[^\"\\])*\"", re.S)


def scan(source):
    code = NON_CODE.sub(lambda m: re.sub(r"[^\n]", " ", m.group()), source)
    hits = []
    for pattern in (DIRECT, BUILDER):
        for match in pattern.finditer(code):
            name = next(group for group in match.groups() if group is not None).lower()
            hits.append((code.count("\n", 0, match.start()) + 1, name))
    return sorted(hits)


def inventory():
    candidates = {}
    details = {}
    for root in ("app", "Modules", "routes"):
        for path in sorted((ROOT / root).rglob("*.php")):
            if any(part in {"vendor", "node_modules", "tests", "Tests"} for part in path.relative_to(ROOT).parts):
                continue
            hits = scan(path.read_text(encoding="utf-8"))
            if hits:
                relative = path.relative_to(ROOT).as_posix()
                candidates[relative] = dict(sorted(collections.Counter(name for _, name in hits).items()))
                details[relative] = hits
    return candidates, details


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--write-baseline", action="store_true", help="Explicitly regenerate the candidate inventory; review changes in PR")
    parser.add_argument("--report", action="store_true", help="List all candidate locations")
    args = parser.parse_args()
    candidates, details = inventory()
    if args.write_baseline:
        BASELINE.write_text(json.dumps(candidates, indent=2, sort_keys=True) + "\n")
    baseline = json.loads(BASELINE.read_text())
    increases = []
    reductions = []
    for path in sorted(candidates.keys() | baseline.keys()):
        actual, old = candidates.get(path, {}), baseline.get(path, {})
        for name in sorted(actual.keys() | old.keys()):
            difference = actual.get(name, 0) - old.get(name, 0)
            if difference > 0:
                increases.append((path, name, difference))
            elif difference < 0:
                reductions.append((path, name, -difference))
    if args.report:
        for path, hits in details.items():
            for line, name in hits:
                print(f"{path}:{line}: {name}")
    for path, name, count in increases:
        lines = ", ".join(str(line) for line, method in details[path] if method == name)
        print(f"NEW CANDIDATE {path}: {name} +{count} (lines {lines})", file=sys.stderr)
    for path, name, count in reductions:
        print(f"REDUCED {path}: {name} -{count}; shrink baseline in the same PR", file=sys.stderr)
    print(f"Audit mutation inventory: {sum(sum(v.values()) for v in candidates.values())} candidates across {len(candidates)} files; {len(increases)} increases, {len(reductions)} reductions.")
    if increases or reductions:
        print("Review each candidate, add audit evidence or document the exception, and update the baseline explicitly.", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
