import { useEffect } from "react";
import { useSearchParams } from "react-router-dom";

/**
 * Deep link support for a notification's contextual action.
 *
 * Reads the record id from the query string (`?reservation=12`, `?order=40`)
 * and scrolls the matching row into view, so the action opens the exact record
 * inside the module that already owns it rather than a generic landing page.
 */
export function useFocusHighlight(param: string): number {
  const [searchParams] = useSearchParams();
  const parsed = Number(searchParams.get(param) ?? "");
  const focusedId = Number.isFinite(parsed) && parsed > 0 ? parsed : 0;

  useEffect(() => {
    if (!focusedId) return;
    const timer = window.setTimeout(() => {
      document
        .querySelector<HTMLElement>(`[data-focus-record="${focusedId}"]`)
        ?.scrollIntoView({ block: "center", behavior: "smooth" });
    }, 300);
    return () => window.clearTimeout(timer);
  }, [focusedId]);

  return focusedId;
}

/** Reads a string record identifier from the query string (for example a chat public id). */
export function useFocusParam(param: string): string {
  const [searchParams] = useSearchParams();
  return searchParams.get(param) ?? "";
}

/** The row classes for the record a notification deep-linked to. */
export function focusRowClass(focusedId: number, recordId: number): string {
  return focusedId === recordId
    ? "ring-2 ring-inset ring-[var(--color-accent)] bg-[var(--accent-bg)]"
    : "";
}
