// Phase 27 — shared types and presentation helpers for the business
// intelligence area. Figures arrive from the API as decimal strings and are
// only formatted here; no calculation happens in the browser.

import api from "./api";
import type { Tone } from "./inventory";

export type ReliabilityCategory = "high" | "moderate" | "low" | "insufficient";

export interface Reliability {
  category: ReliabilityCategory;
  label: string;
  reason: string;
  metrics?: Record<string, unknown>;
}

export interface Backtest {
  status: string;
  horizon_days?: number;
  folds?: number;
  mae?: string;
  wape?: string | null;
  baseline_mae?: string;
  baseline_wape?: string | null;
  mean_actual?: string;
  beats_baseline?: boolean;
  improvement_percentage?: string | null;
  reason?: string;
  notes?: string[];
}

export interface ForecastPoint {
  date: string;
  value: number;
}

export interface ForecastCore {
  status: "ok" | "insufficient_data";
  method: string;
  method_label: string;
  total: string;
  daily_average: string;
  points: ForecastPoint[];
  history?: {
    from: string;
    to: string;
    days: number;
    observations: number;
    non_zero_days: number;
  };
  backtest: Backtest | null;
  reliability: Reliability;
}

export interface Warning {
  code: string;
  message: string;
}

export interface FreshnessRow {
  key: string;
  label: string;
  latest: string | null;
  age_hours: number | null;
  stale: boolean;
}

export interface Definition {
  key: string;
  definition: string;
}

export interface IngredientRow {
  stock_item_id: number;
  name: string;
  sku: string;
  base_unit: string | null;
  confirmed_requirement: string;
  expected_requirement: string;
  forecast_only_requirement: string;
  gross_requirement: string;
  available_stock: string;
  committed_stock: string;
  incoming_stock: string;
  incoming_beyond_window: string;
  purchasing_requirement: string;
  minimum_stock: string | null;
  below_minimum: boolean;
  recipe_references: { reference: string; version_number: number; menu_item: string }[];
  warnings: string[];
}

export interface IngredientForecast {
  generated_at: string;
  window: { from: string; to: string; horizon_days: number; location_id: number | null };
  history: ForecastCore["history"];
  forecast: ForecastCore;
  demand: {
    forecast_meals: string;
    confirmed_meals: string;
    expected_meals: string;
    forecast_only_meals: string;
    menu_items: {
      menu_item_id: number;
      name: string;
      share_percentage: string;
      confirmed_portions: string;
      expected_portions: string;
      forecast_only_portions: string;
      expected_total_portions: string;
    }[];
  };
  ingredients: IngredientRow[];
  summary: { ingredients: number; purchasing_items: number; shortage_items: number; unresolved: number };
  unresolved: { source: string; item_name: string; reason: string }[];
  warnings: Warning[];
  data_freshness: FreshnessRow[];
  definitions: Definition[];
  run?: { id: number; reference: string; created_at: string | null };
}

export interface ProductionForecast {
  generated_at: string;
  window: { from: string; to: string; horizon_days: number };
  forecast: ForecastCore;
  confirmed: { jobs: number; meals: number; daily: ForecastPoint[] };
  peaks: { date: string; meals: number } | null;
  stations: {
    station: string;
    historical_meals: string;
    minutes_per_meal: string | null;
    forecast_meals: string;
    forecast_minutes: string | null;
    forecast_hours: string | null;
  }[];
  durations: {
    jobs_with_duration: number;
    average_minutes_per_job: string | null;
    average_meals_per_job: string | null;
    late_job_rate: string | null;
    expected_late_jobs: string | null;
  };
  special_meals: { historical_special_meals: number; historical_meals: number; share_percentage: string | null; note: string };
  capacity: { status: string; message: string };
  warnings: Warning[];
  data_freshness: FreshnessRow[];
  definitions: Definition[];
  run?: { id: number; reference: string; created_at: string | null };
}

export interface PurchasingSuggestion {
  stock_item_id: number;
  name: string;
  sku: string;
  base_unit: string | null;
  expected_requirement: string;
  available_stock: string;
  committed_stock: string;
  incoming_stock: string;
  minimum_stock: string | null;
  below_minimum: boolean;
  suggested_quantity: string;
  daily_usage_average: string | null;
  days_of_cover: number | null;
  suppliers: { id: number; name: string; code: string }[];
  supplier_lead_time: { status: string; message: string };
  explanation: (string | null)[];
  advisory: string;
}

export interface PurchasingResult {
  generated_at: string;
  window: { from: string; to: string; horizon_days: number };
  suggestions: PurchasingSuggestion[];
  summary: { suggestions: number; below_minimum: number };
  warnings: Warning[];
  safeguards: string[];
  run?: { id: number; reference: string };
}

export interface MenuPlanningItem {
  menu_item_id: number;
  name: string;
  category: string | null;
  menu_price: string;
  quantity_sold: number;
  revenue: string;
  orders: number;
  recipe_reference: string | null;
  cost: {
    status: string;
    cost_per_portion: string | null;
    margin_amount: string | null;
    margin_percentage: string | null;
    food_cost_percentage: string | null;
  } | null;
  allergens: string[] | null;
  allergens_verified: boolean;
  ingredient_constraints: { name: string; available: string; minimum: string | null }[];
}

export interface MenuPlanningResult {
  generated_at: string;
  period: { label: string };
  items: MenuPlanningItem[];
  insights: {
    top_sellers: MenuPlanningItem[];
    low_demand: MenuPlanningItem[];
    best_margins: MenuPlanningItem[];
    lowest_margins: MenuPlanningItem[];
    constrained_ingredients: { name: string; available: string; minimum: string | null; menu_item: string }[];
    weekday_demand: Record<string, number>;
  };
  suggestions: { type: string; message: string; basis: string }[];
  warnings: Warning[];
  limitations: string[];
}

export interface SalesResult {
  generated_at: string;
  period: { label: string };
  currency: string;
  sales: {
    orders: number;
    order_value: string;
    average_order_value: string;
    by_order_type: { order_type: string; orders: number; value: string }[];
    by_programme: { programme: string; orders: number; value: string }[];
    definition: string;
  };
  commercial_documents: {
    quotations: { count: number; value: string; definition: string };
    invoices: { count: number; value: string; definition: string };
    credit_notes: { count: number; value: string; definition: string };
  };
  cash: {
    receipts: { count: number; value: string; definition: string };
    refunds: { count: number; value: string; definition: string };
    outstanding_receivables: { currency: string; outstanding: string }[];
  };
  top_items: { name: string; quantity: number; revenue: string }[];
  warnings: Warning[];
  definitions: Definition[];
}

export interface ProfitabilityResult {
  generated_at: string;
  period: { label: string };
  currency: string;
  profitability: {
    order_value: string;
    estimated_food_cost: string | null;
    estimated_gross_margin: string | null;
    estimated_gross_margin_percentage: string | null;
    cost_coverage_percentage: string | null;
    net_profit: null;
    net_profit_reason: string;
    definition: string;
  };
  warnings: Warning[];
}

export interface ReservationResult {
  generated_at: string;
  period: { label: string };
  reservations: {
    by_status: { status: string; requests: number; guests: number }[];
    requests: number;
    confirmed: number;
    cancelled: number;
    conversion_percentage: string | null;
    note: string;
  };
  warnings: Warning[];
  definitions: Definition[];
}

export interface EventResult {
  generated_at: string;
  period: { label: string };
  events: {
    by_status: { status: string; requests: number; guests: number }[];
    confirmed_events_in_period: number;
    confirmed_guests_in_period: number;
    quotations_issued: number;
    quotations_accepted: number;
    quotation_acceptance_percentage: string | null;
    note: string;
  };
  upcoming: { from: string; to: string; confirmed_events: number; confirmed_guests: number };
  forecast: ForecastCore;
  warnings: Warning[];
  definitions: Definition[];
}

export interface Anomaly {
  key: string;
  module: string;
  label: string;
  occurred_at: string;
  observed: string;
  baseline: string;
  unit: string;
  rule: string;
  severity: "high" | "medium" | "low";
  explanation: string;
  investigation: string;
  source_references: { type: string; id?: number; reference?: string; item?: string; supplier?: string }[];
  acknowledgement: { acknowledged_at: string; note: string | null } | null;
}

export interface AnomalyResult {
  generated_at: string;
  window: { from: string; to: string; days: number; baseline_from: string; baseline_to: string };
  anomalies: Anomaly[];
  summary: { total: number; high: number; medium: number; low: number; unacknowledged: number };
  rules: { key: string; description: string }[];
  limitations: string[];
}

export interface AssistantProvider {
  name: string;
  status: string;
  external: boolean;
  label: string;
}

export interface AssistantStatus {
  provider: AssistantProvider;
  tools: { slug: string; label: string; examples: string[] }[];
  notes: string[];
}

export interface AssistantComparisonSide {
  period: { label: string; from: string; to: string } | null;
  figures: Record<string, unknown>;
}

/**
 * Present only on a follow-up. It states whether a comparison was actually
 * measured by re-running the previous tool, so the UI never implies a figure
 * that was not calculated.
 */
export interface AssistantComparison {
  status: "measured" | "unavailable" | "denied" | "not_requested";
  tool: string;
  basis: "measured_by_same_tool" | "not_measured" | "previous_answer_only";
  previous: AssistantComparisonSide | null;
  current: AssistantComparisonSide | null;
}

export interface AssistantAnswer {
  reference: string;
  status: "answered" | "insufficient_data" | "denied" | "unsupported" | "provider_unavailable";
  question: string;
  tool: string | null;
  answer: string;
  figures: Record<string, unknown>;
  currency: string;
  period: { label: string; from: string; to: string } | null;
  sources: { type: string; description: string }[];
  basis: string[];
  assumptions: string[];
  limitations: string[];
  warnings: Warning[];
  comparison?: AssistantComparison | null;
  provider: AssistantProvider;
  prompt_injection_flagged: boolean;
  duration_ms: number;
  created_at: string | null;
}

export interface DashboardSectionMap {
  ingredient_forecast?: {
    forecast_meals: string;
    confirmed_meals: string;
    ingredients: number;
    at_risk: number;
    reliability: Reliability;
    method: string;
    top_risks: { name: string; base_unit: string | null; purchasing_requirement: string; available_stock: string }[];
  };
  purchasing?: { suggestions: number; below_minimum: number; note: string };
  production?: {
    forecast_meals: string;
    confirmed_meals: number;
    peak: { date: string; meals: number } | null;
    capacity: string;
    reliability: Reliability;
  };
  sales?: { orders: number; order_value: string; average_order_value: string; receipts: string; definition: string };
  profitability?: { estimated_gross_margin: string | null; estimated_gross_margin_percentage: string | null; net_profit: null; reason: string };
  reservations?: { requests: number; confirmed: number; cancelled: number; conversion_percentage: string | null };
  events?: { confirmed_events: number; confirmed_guests: number; upcoming: { confirmed_events: number; confirmed_guests: number } };
  anomalies?: { summary: AnomalyResult["summary"]; top: Anomaly[] };
}

export interface DashboardResult {
  generated_at: string;
  sections: DashboardSectionMap;
  warnings: Warning[];
  data_freshness: FreshnessRow[];
}

export const RELIABILITY_TONES: Record<ReliabilityCategory, Tone> = {
  high: "success",
  moderate: "info",
  low: "warning",
  insufficient: "danger",
};

export const SEVERITY_TONES: Record<Anomaly["severity"], Tone> = {
  high: "danger",
  medium: "warning",
  low: "info",
};

export function formatMoney(value: string | number | null | undefined, currency = "GHS"): string {
  if (value === null || value === undefined || value === "") return "—";
  const numeric = Number(value);
  if (!Number.isFinite(numeric)) return "—";
  return new Intl.NumberFormat("en-GH", { style: "currency", currency, maximumFractionDigits: 2 }).format(numeric);
}

export function formatPercent(value: string | number | null | undefined): string {
  if (value === null || value === undefined || value === "") return "—";
  const numeric = Number(value);
  return Number.isFinite(numeric) ? `${numeric.toFixed(2)}%` : "—";
}

export function formatDay(value: string | null | undefined): string {
  if (!value) return "—";
  const date = new Date(value.length <= 10 ? `${value}T00:00:00` : value);
  return Number.isNaN(date.getTime()) ? "—" : date.toLocaleDateString(undefined, { day: "numeric", month: "short", year: "numeric" });
}

export function formatDateTime(value: string | null | undefined): string {
  if (!value) return "Never";
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? value : date.toLocaleString(undefined, { dateStyle: "medium", timeStyle: "short" });
}

export const HORIZON_OPTIONS = [7, 14, 21, 28] as const;

/**
 * Download an authorised intelligence CSV. The request goes through the shared
 * API client so the staff bearer token is sent; the backend still enforces the
 * report permission and the export permission on every call.
 */
export async function downloadIntelligenceExport(path: string, params: Record<string, unknown>): Promise<void> {
  const query = new URLSearchParams();
  Object.entries(params).forEach(([key, value]) => {
    if (value !== undefined && value !== null && value !== "") query.set(key, String(value));
  });
  const suffix = query.toString();
  const response = await api.get(`${path}${suffix ? `?${suffix}` : ""}`, { responseType: "blob" });

  const disposition = String(response.headers["content-disposition"] ?? "");
  const filename = /filename="?([^";]+)"?/.exec(disposition)?.[1] ?? "intelligence-export.csv";
  const url = URL.createObjectURL(response.data as Blob);
  const anchor = document.createElement("a");
  anchor.href = url;
  anchor.download = filename;
  anchor.click();
  URL.revokeObjectURL(url);
}
