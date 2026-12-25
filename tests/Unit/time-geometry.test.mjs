import assert from "node:assert/strict";
import test from "node:test";
import { computePlannerTimeRange } from "../../resources/js/pages/administrators/scheduling/lib/time-geometry.ts";

test("uses default 07:00-21:00 range when no policy or out-of-range sessions exist", () => {
    const range = computePlannerTimeRange(null, [
        { schedules: [{ start_time: "08:00", end_time: "10:00" }] },
    ]);

    assert.equal(range.startHour, 7);
    assert.equal(range.endHour, 21);
    assert.equal(range.expandedBeyondConfigured, false);
    assert.equal(range.hasOutOfRangeSessions, false);
    assert.equal(range.hours.length, 14);
});

test("expands range automatically for sessions before 07:00 and after 21:00", () => {
    const range = computePlannerTimeRange(
        { operating_hours_start: "07:00", operating_hours_end: "21:00" },
        [
            {
                schedules: [
                    { start_time: "05:30", end_time: "07:00" },
                    { start_time: "21:15", end_time: "23:15" },
                ],
            },
        ],
    );

    assert.equal(range.startHour, 5);
    assert.equal(range.endHour, 24);
    assert.equal(range.expandedBeyondConfigured, true);
    assert.equal(range.hasOutOfRangeSessions, true);
    assert.equal(range.hours[0], 5);
    assert.equal(range.hours[range.hours.length - 1], 23);
});

test("honors non-default institution operating hours including 24:00", () => {
    const range = computePlannerTimeRange(
        { operating_hours_start: "00:00", operating_hours_end: "24:00" },
        [{ schedules: [{ start_time: "02:00", end_time: "04:00" }] }],
    );

    assert.equal(range.startHour, 0);
    assert.equal(range.endHour, 24);
    assert.equal(range.configuredStartHour, 0);
    assert.equal(range.configuredEndHour, 24);
    assert.equal(range.expandedBeyondConfigured, false);
    assert.equal(range.hours.length, 24);
});
