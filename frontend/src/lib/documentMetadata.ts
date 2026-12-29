/**
 * Page metadata that names the restaurant. `index.html` ships neutral text, so
 * a renamed restaurant is never described under an old name; the saved name is
 * filled in as soon as `/content` answers.
 *
 * Crawlers that do not run JavaScript only see the neutral text.
 */
export function applyBrandedMetadata(name: string): void {
  if (typeof document === "undefined" || !name.trim()) return;
  const title = `${name.trim()} | Fine Dining & Takeaway`;
  const description = `Fine dining, takeaway, delivery, catering and reservations at ${name.trim()}.`;
  // Only replace the shipped title: a page that names itself keeps its own.
  if (document.title === "Fine Dining & Takeaway") document.title = title;
  document.querySelector('meta[name="description"]')?.setAttribute("content", description);
  document.querySelector('meta[property="og:title"]')?.setAttribute("content", title);
  document.querySelector('meta[property="og:description"]')?.setAttribute("content", description);
}
