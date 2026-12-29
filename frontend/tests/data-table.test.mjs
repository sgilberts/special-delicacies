import assert from "node:assert/strict";
import test from "node:test";
import {
  DEFAULT_PAGE_SIZE,
  PAGE_SIZE_OPTIONS,
  ariaSortFor,
  clampPage,
  compareValues,
  nextSort,
  paginateRows,
  rangeLabel,
  serverSortParams,
  sortRows,
} from "../src/lib/tableModel.ts";

// ---------------------------------------------------------------- page sizes

test("the default page size is 10 and the selector offers the agreed options", () => {
  assert.equal(DEFAULT_PAGE_SIZE, 10);
  assert.deepEqual([...PAGE_SIZE_OPTIONS], [5, 10, 20, 25, 50, 100]);
});

test("every page size shows the right slice of the same records", () => {
  const rows = Array.from({ length: 125 }, (_, index) => ({ id: index + 1 }));
  for (const size of PAGE_SIZE_OPTIONS) {
    const slice = paginateRows(rows, 1, size);
    assert.equal(slice.pageSize, size);
    assert.equal(slice.rows.length, Math.min(size, 125));
    assert.equal(slice.pageCount, Math.ceil(125 / size));
    assert.equal(slice.from, 1);
    assert.equal(slice.to, Math.min(size, 125));
    assert.equal(slice.total, 125);
  }
});

test("changing the page size keeps a valid page and never drops or repeats a record", () => {
  const rows = Array.from({ length: 125 }, (_, index) => ({ id: index + 1 }));
  // Page 13 of 10-row pages (records 121-125) is out of range at 20 rows/page.
  const shrunk = paginateRows(rows, 13, 20);
  assert.equal(shrunk.page, 7);
  assert.equal(shrunk.from, 121);
  assert.equal(shrunk.to, 125);

  // Walking every page at every size visits each record exactly once.
  for (const size of PAGE_SIZE_OPTIONS) {
    const seen = [];
    const pageCount = Math.ceil(rows.length / size);
    for (let page = 1; page <= pageCount; page += 1) {
      seen.push(...paginateRows(rows, page, size).rows.map((row) => row.id));
    }
    assert.deepEqual(seen, rows.map((row) => row.id), `page size ${size} must cover every record once`);
  }
});

test("an empty result set reports zero and a single empty page", () => {
  const slice = paginateRows([], 1, 10);
  assert.equal(slice.total, 0);
  assert.equal(slice.page, 1);
  assert.equal(slice.pageCount, 1);
  assert.deepEqual(slice.rows, []);
  assert.equal(rangeLabel(slice), "Showing 0 of 0 records");
});

test("the range label reads like a person expects", () => {
  assert.equal(rangeLabel({ from: 1, to: 10, total: 125 }), "Showing 1–10 of 125 records");
  assert.equal(rangeLabel({ from: 121, to: 125, total: 125 }), "Showing 121–125 of 125 records");
  assert.equal(rangeLabel({ from: 1, to: 1, total: 1 }), "Showing 1–1 of 1 record");
});

test("clampPage keeps a page inside the available range", () => {
  assert.equal(clampPage(0, 5), 1);
  assert.equal(clampPage(-3, 5), 1);
  assert.equal(clampPage(9, 5), 5);
  assert.equal(clampPage(3, 5), 3);
  assert.equal(clampPage(4, 0), 1);
});

// ------------------------------------------------------------------ sorting

test("text sorts case-insensitively and numerically for references", () => {
  assert.ok(compareValues("apple", "Banana", "text") < 0);
  assert.ok(compareValues("INV-9", "INV-10", "reference") < 0);
  assert.ok(compareValues("INV-10", "INV-9", "reference") > 0);
});

test("money and numbers sort by value, not by their formatted text", () => {
  assert.ok(compareValues("GH₵ 900.00", "GH₵ 1,200.00", "currency") < 0);
  assert.ok(compareValues("GH₵ 1,200.00", "GH₵ 900.00", "currency") > 0);
  assert.ok(compareValues(9, 10, "number") < 0);
  assert.equal(compareValues("GH₵ 1,200.00", "1 200", "currency"), 0);
});

test("dates and date-times sort chronologically", () => {
  assert.ok(compareValues("2026-01-09", "2026-01-10", "date") < 0);
  assert.ok(compareValues("2026-01-10 09:00:00", "2026-01-10 10:00:00", "date") < 0);
  assert.ok(compareValues("2025-12-31T23:00:00Z", "2026-01-01T00:00:00Z", "date") < 0);
});

test("empty values sort last in both directions and sorting is stable", () => {
  const rows = [
    { id: 1, name: "b" },
    { id: 2, name: "" },
    { id: 3, name: "a" },
    { id: 4, name: "a" },
  ];
  const accessors = { name: { accessor: (row) => row.name, type: "text" } };
  const ascending = sortRows(rows, { key: "name", direction: "asc" }, accessors);
  assert.deepEqual(ascending.map((row) => row.id), [3, 4, 1, 2]);
  const descending = sortRows(rows, { key: "name", direction: "desc" }, accessors);
  assert.deepEqual(descending.map((row) => row.id), [1, 3, 4, 2]);
});

test("sorting does not mutate the rows it is given, and pagination follows the sort", () => {
  const rows = Array.from({ length: 30 }, (_, index) => ({ id: index + 1, amount: (index * 37) % 30 }));
  const accessors = { amount: { accessor: (row) => row.amount, type: "number" } };
  const sorted = sortRows(rows, { key: "amount", direction: "desc" }, accessors);
  assert.deepEqual(rows.map((row) => row.id), Array.from({ length: 30 }, (_, index) => index + 1));
  const second = paginateRows(sorted, 2, 10);
  assert.deepEqual(
    second.rows.map((row) => row.amount),
    sorted.slice(10, 20).map((row) => row.amount),
  );
});

test("an unsortable or unknown column leaves the caller's order alone", () => {
  const rows = [{ id: 3 }, { id: 1 }, { id: 2 }];
  assert.deepEqual(sortRows(rows, { key: "actions", direction: "asc" }, {}).map((row) => row.id), [3, 1, 2]);
  assert.deepEqual(sortRows(rows, null, {}).map((row) => row.id), [3, 1, 2]);
});

test("a header cycles ascending, descending, then back to the natural order", () => {
  assert.deepEqual(nextSort(null, "amount"), { key: "amount", direction: "asc" });
  assert.deepEqual(nextSort({ key: "amount", direction: "asc" }, "amount"), { key: "amount", direction: "desc" });
  assert.equal(nextSort({ key: "amount", direction: "desc" }, "amount"), null);
  assert.deepEqual(nextSort({ key: "amount", direction: "desc" }, "date"), { key: "date", direction: "asc" });
});

test("aria-sort describes the current direction for screen readers", () => {
  assert.equal(ariaSortFor(null, "amount"), "none");
  assert.equal(ariaSortFor({ key: "amount", direction: "asc" }, "amount"), "ascending");
  assert.equal(ariaSortFor({ key: "amount", direction: "desc" }, "amount"), "descending");
  assert.equal(ariaSortFor({ key: "date", direction: "asc" }, "amount"), "none");
});

test("server requests carry a validated sort key and direction, or nothing", () => {
  assert.deepEqual(serverSortParams({ key: "received_at", direction: "desc" }), { sort: "received_at", direction: "desc" });
  assert.deepEqual(serverSortParams(null), {});
});
