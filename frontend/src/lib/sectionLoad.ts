export type SectionLoadState = "loading" | "ready" | "forbidden" | "error";

export function sectionFailureState(cause: unknown): SectionLoadState {
  const status = (cause as { response?: { status?: number } })?.response?.status;
  if (status === 403) return "forbidden";
  return "error";
}

export function showsEmptyState(state: SectionLoadState): boolean {
  return state === "ready";
}
