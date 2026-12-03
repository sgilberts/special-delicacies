/** Phase 18 — one milestone in a unified tracking timeline. */
export interface TrackingTimelineEvent {
  key: string;
  at: string | null;
  label: string;
  status?: string | null;
}

export interface TrackingSummary {
  current_status: string;
  next_step: string | null;
  events: TrackingTimelineEvent[];
}
