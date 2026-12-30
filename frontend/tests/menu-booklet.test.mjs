import assert from "node:assert/strict";
import test from "node:test";
import {
  buildBookletPages,
  countNumberedPages,
  DEFAULT_PAGE_BUDGET,
  estimateItemUnits,
  toLeaves,
  visiblePages,
} from "../src/lib/menuBooklet.ts";

// The flip-book menu prints one category per page from the live /menu payload.

function item(id, name, description = "A dish.", price = 40, extra = {}) {
  return {
    id,
    menu_category_id: 1,
    name,
    slug: `dish-${id}`,
    description,
    price,
    is_available: true,
    ...extra,
  };
}

function category(id, name, items, description = "") {
  return {
    id,
    name,
    slug: `category-${id}`,
    description,
    is_active: true,
    available_items: items,
  };
}

const shortMenu = [
  category(1, "Starters", [item(1, "Kelewele"), item(2, "Snail Croquettes")], "Warm bites."),
  category(2, "Mains", [item(3, "Jollof & Chicken"), item(4, "Waakye Platter"), item(5, "Tilapia & Banku")]),
  category(3, "Drinks", [item(6, "Sobolo Cooler")]),
];

test("the booklet opens with a cover and an inside cover before any dish", () => {
  const pages = buildBookletPages(shortMenu);
  assert.equal(pages[0].kind, "cover");
  assert.equal(pages[1].kind, "welcome");
  assert.equal(pages[0].number, undefined);
  assert.equal(pages[1].number, undefined);
});

test("every available dish appears exactly once", () => {
  const pages = buildBookletPages(shortMenu);
  const printed = pages.filter((page) => page.kind === "category").flatMap((page) => page.items ?? []);
  assert.deepEqual(
    printed.map((dish) => dish.id).sort((a, b) => a - b),
    [1, 2, 3, 4, 5, 6],
  );
});

test("each category keeps its own page and heading", () => {
  const pages = buildBookletPages(shortMenu);
  const categoryPages = pages.filter((page) => page.kind === "category");
  assert.equal(categoryPages.length, 3);
  assert.deepEqual(
    categoryPages.map((page) => page.category?.name),
    ["Starters", "Mains", "Drinks"],
  );
  assert.deepEqual(
    categoryPages.map((page) => page.items?.length),
    [2, 3, 1],
  );
});

test("an overflowing category continues onto more pages under the same heading", () => {
  const longDescription =
    "Charcoal-grilled over embers with a slow-simmered pepper reduction, garden herbs and a side of fried plantain.";
  const dishes = Array.from({ length: 9 }, (_, index) => item(index + 10, `Dish number ${index + 1}`, longDescription));
  const pages = buildBookletPages([category(9, "Grill & Mains", dishes)]);
  const parts = pages.filter((page) => page.kind === "category");

  assert.ok(parts.length > 1, "a long category must continue on another page");
  for (const page of parts) {
    assert.equal(page.category?.name, "Grill & Mains");
    assert.equal(page.parts, parts.length);
  }
  assert.deepEqual(
    parts.map((page) => page.part),
    parts.map((_, index) => index + 1),
  );
  assert.deepEqual(
    parts.flatMap((page) => page.items ?? []).map((dish) => dish.id).sort((a, b) => a - b),
    dishes.map((dish) => dish.id).sort((a, b) => a - b),
  );
});

test("no page holds more dishes than its height budget allows", () => {
  const dishes = Array.from({ length: 12 }, (_, index) => item(index + 30, `Dish ${index}`));
  const pages = buildBookletPages([category(4, "Sides", dishes)]);
  for (const page of pages.filter((entry) => entry.kind === "category")) {
    const used = (page.items ?? []).reduce((total, dish) => total + estimateItemUnits(dish), 0);
    assert.ok(used <= DEFAULT_PAGE_BUDGET, `page used ${used} units`);
  }
});

test("unavailable dishes and empty categories are never printed", () => {
  const pages = buildBookletPages([
    category(5, "Proteins", [item(40, "Sold Out Fish", "Gone.", 90, { is_available: false })]),
    category(6, "Empty", []),
    category(7, "Snacks", [item(41, "Yam Chips")]),
  ]);
  const printed = pages.filter((page) => page.kind === "category");
  assert.equal(printed.length, 1);
  assert.equal(printed[0].category?.name, "Snacks");
});

test("page numbers run in order and stop at the total", () => {
  const pages = buildBookletPages(shortMenu);
  const numbered = pages.filter((page) => page.number !== undefined);
  assert.equal(countNumberedPages(pages), numbered.length);
  assert.deepEqual(
    numbered.map((page) => page.number),
    numbered.map((_, index) => index + 1),
  );
  assert.equal(numbered[numbered.length - 1].kind, "closing");
});

test("a spread leaf carries a right page and its left-hand back", () => {
  const pages = buildBookletPages(shortMenu);
  const leaves = toLeaves(pages, "spread");
  assert.equal(leaves[0].front.kind, "cover");
  assert.equal(leaves[0].back?.kind, "welcome");
  assert.equal(visiblePages(leaves, 0).left, null);
  assert.equal(visiblePages(leaves, 0).right?.kind, "cover");
  assert.equal(visiblePages(leaves, 1).left?.kind, "welcome");
  assert.equal(visiblePages(leaves, 1).right?.kind, "category");
});

test("a single-page booklet turns one page at a time", () => {
  const pages = buildBookletPages(shortMenu);
  const leaves = toLeaves(pages, "single");
  assert.equal(leaves.length, pages.length);
  assert.ok(leaves.every((leaf) => leaf.back === null));
  assert.equal(visiblePages(leaves, 1).right?.kind, "welcome");
});

test("the closing page always lands on a left-hand leaf with the back cover beside it", () => {
  for (const categories of [shortMenu, shortMenu.slice(0, 2)]) {
    const pages = buildBookletPages(categories);
    const leaves = toLeaves(pages, "spread");
    const closingLeaf = leaves.findIndex((leaf) => leaf.back?.kind === "closing");
    assert.ok(closingLeaf >= 0, "closing page must be a left-hand page");
    assert.equal(leaves[closingLeaf + 1]?.front.kind, "back-cover");
  }
});
