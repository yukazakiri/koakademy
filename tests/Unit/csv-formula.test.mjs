import assert from "node:assert/strict";
import test from "node:test";
import { escapeCsvCell } from "../../resources/js/lib/csv.ts";

test("neutralizes formulas and control-prefixed text in spreadsheet CSV values", () => {
    for (const cell of ["=1+1", "+CMD", "-formula", "@SUM", "  =formula", "\tname", "\rname"]) {
        assert.equal(escapeCsvCell(cell), `"'${cell}"`);
    }
    assert.equal(escapeCsvCell('A "name"'), '"A ""name"""');
    assert.equal(escapeCsvCell(-10), '"-10"');
    assert.equal(escapeCsvCell(null), '""');
});
