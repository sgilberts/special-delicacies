import type { MenuCategory, MenuItem } from "@/types/api";

/**
 * Pagination for the flip-book menu booklet.
 *
 * The booklet prints one food category per page, using the very same
 * `/menu` payload the Menu page renders, so an administrator's edit shows up
 * in both places. A category that does not fit on one page continues on the
 * next page under the same heading.
 */

export type BookletPageKind = "cover" | "welcome" | "category" | "closing" | "back-cover" | "blank";

export interface BookletPage {
  /** Stable React key. */
  key: string;
  kind: BookletPageKind;
  /** Printed page number (1-based). Unnumbered leaves such as covers have none. */
  number?: number;
  category?: MenuCategory;
  items?: MenuItem[];
  /** Which part of a split category this is, e.g. 2 of 3. */
  part?: number;
  parts?: number;
}

export type BookletMode = "spread" | "single";

export interface BookletLeaf {
  front: BookletPage;
  back: BookletPage | null;
}

/** Roughly how many characters of the display face fit on one printed line. */
const NAME_CHARS_PER_LINE = 30;
/** Body copy is smaller, so more of it fits on a line. */
const DESCRIPTION_CHARS_PER_LINE = 42;
/**
 * Vertical room a page can give to dishes, in page-font ems. Sized for the
 * smallest printed page (a phone), so nothing is ever clipped on any screen.
 */
export const DEFAULT_PAGE_BUDGET = 21;

/** Estimated height of one dish, in page-font ems, used to fill each page. */
export function estimateItemUnits(item: MenuItem): number {
  const nameLines = Math.max(1, Math.ceil(item.name.length / NAME_CHARS_PER_LINE));
  const descriptionLines = Math.max(
    1,
    Math.ceil((item.description ?? "").trim().length / DESCRIPTION_CHARS_PER_LINE),
  );
  return nameLines * 1.35 + descriptionLines * 1.1 + 1;
}

function splitItems(items: MenuItem[], budget: number): MenuItem[][] {
  const pages: MenuItem[][] = [];
  let current: MenuItem[] = [];
  let used = 0;

  for (const item of items) {
    const cost = estimateItemUnits(item);
    if (current.length > 0 && used + cost > budget) {
      pages.push(current);
      current = [];
      used = 0;
    }
    current.push(item);
    used += cost;
  }
  if (current.length > 0) pages.push(current);
  return pages;
}

/**
 * Build the printed booklet: front cover, inside cover, one page per category
 * part, a closing page and the back cover.
 *
 * A blank leaf is slipped in when needed so the closing page always falls on a
 * left-hand page and the back cover closes the book on the right.
 */
export function buildBookletPages(
  categories: MenuCategory[],
  options: { budget?: number } = {},
): BookletPage[] {
  const budget = options.budget ?? DEFAULT_PAGE_BUDGET;

  const categoryPages: BookletPage[] = [];
  for (const category of categories) {
    const items = (category.available_items ?? []).filter((item) => item.is_available !== false);
    if (items.length === 0) continue;
    const parts = splitItems(items, budget);
    parts.forEach((chunk, index) => {
      categoryPages.push({
        key: `category-${category.id}-${index + 1}`,
        kind: "category",
        category,
        items: chunk,
        part: index + 1,
        parts: parts.length,
      });
    });
  }

  const pages: BookletPage[] = [
    { key: "cover", kind: "cover" },
    { key: "welcome", kind: "welcome" },
  ];

  // Keep the closing page on a left-hand leaf whatever the category count is.
  if (categoryPages.length % 2 === 0) {
    pages.push({ key: "blank", kind: "blank" });
  }

  pages.push(...categoryPages, { key: "closing", kind: "closing" }, { key: "back-cover", kind: "back-cover" });

  let number = 0;
  return pages.map((page) => {
    if (page.kind === "category" || page.kind === "closing") {
      number += 1;
      return { ...page, number };
    }
    return page;
  });
}

/** How many printed, numbered pages the booklet holds. */
export function countNumberedPages(pages: BookletPage[]): number {
  return pages.reduce((total, page) => (page.number ? total + 1 : total), 0);
}

/**
 * Leaves are what physically turn. A spread leaf carries a right-hand page
 * (front) and its left-hand back; a single-page booklet turns one page at a time
 * with a blank back.
 */
export function toLeaves(pages: BookletPage[], mode: BookletMode): BookletLeaf[] {
  if (mode === "single") {
    return pages
      .filter((page) => page.kind !== "blank")
      .map((page) => ({ front: page, back: null }));
  }
  const leaves: BookletLeaf[] = [];
  for (let index = 0; index < pages.length; index += 2) {
    leaves.push({ front: pages[index], back: pages[index + 1] ?? null });
  }
  return leaves;
}

/** The pages a reader can see with `turned` leaves already flipped. */
export function visiblePages(leaves: BookletLeaf[], turned: number): {
  left: BookletPage | null;
  right: BookletPage | null;
} {
  const previous = turned > 0 ? leaves[turned - 1] : null;
  const current = leaves[turned] ?? null;
  return { left: previous?.back ?? null, right: current?.front ?? null };
}
