import type { Tone } from "@/lib/inventory";

export interface Reliability {
  category: "high" | "medium" | "low" | "insufficient";
  label: string;
  reason: string;
}

export interface Warning {
  code: string;
  message: string;
}

export interface FreshnessRow {
  key: string;
  label: string;
  latest: string | null;
  stale: boolean;
}

export interface ForecastPoint {
  date: string;
  value: number;
}

export interface ForecastCore {
  method_label: string;
  reliability: Reliability;
  history?: {
    observations: number;
    from: string;
    to: string;
    non_zero_days: number;
  };
  backtest?: {
    status: "evaluated" | "skipped";
    mae?: number | null;
    wape?: number | null;
    baseline_mae?: number | null;
    beats_baseline?: boolean;
    improvement_percentage?: number | null;
    reason?: string;
  };
}

export interface Definition {
  key: string;
  definition: string;
}

export interface Anomaly {
  id: string;
  severity: "high" | "medium" | "low";
  title: string;
  description: string;
  detected_at: string;
  acknowledged?: boolean;
}

export const RELIABILITY_TONES: Record<Reliability["category"], Tone> = {
  high: "success",
  medium: "info",
  low: "warning",
  insufficient: "neutral",
};

export const SEVERITY_TONES: Record<Anomaly["severity"], Tone> = {
  high: "danger",
  medium: "warning",
  low: "info",
};

export function formatDateTime(value: string | null | undefined): string {
  if (!value) return "—";
  const d = new Date(value);
  return Number.isNaN(d.getTime())
    ? "—"
    : d.toLocaleString(undefined, { day: "2-digit", month: "short", hour: "2-digit", minute: "2-digit" });
}

export function formatDay(value: string): string {
  const d = new Date(value);
  return Number.isNaN(d.getTime()) ? value : d.toLocaleDateString(undefined, { month: "short", day: "numeric" });
}

export function formatPercent(value: number | null | undefined): string {
  if (value === null || value === undefined || Number.isNaN(value)) return "—";
  return `${value.toFixed(1)}%`;
}
