import assert from "node:assert/strict";
import { test } from "node:test";
import { formatPhp } from "../../resources/js/pages/enrollment/format-php.ts";

test("continuing enrollment currency displays cent values and whole amounts consistently", () => {
    assert.equal(formatPhp(0), "₱0.00");
    assert.equal(formatPhp(0.01), "₱0.01");
    assert.equal(formatPhp(125.75), "₱125.75");
    assert.equal(formatPhp(3500), "₱3,500.00");
    assert.equal(formatPhp(1525.75), "₱1,525.75");
});
