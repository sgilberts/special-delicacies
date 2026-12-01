// Phase 22 — shared types and presentation helpers for recipes, ingredient
// requirements and production ingredient issues. Quantities and amounts arrive
// from the API as decimal strings.

import type { PageMeta, Tone } from "./inventory";

export interface RecipeCategory {
  id: number;
  name: string;
  slug?: string;
  description?: string | null;
  recipes_count?: number;
  is_active?: boolean;
}

export interface RecipeMenuItem {
  id: number;
  name: string;
  price: string;
}

export interface RecipeVersionSummary {
  id: number;
  version_number: number;
  status: string;
  status_label?: string;
  ingredients_count: number | null;
  portion_count?: number | null;
  yield_quantity?: string | null;
  approved_at?: string | null;
  rejection_reason?: string | null;
}

export interface RecipeRow {
  id: number;
  reference: string;
  name: string;
  description: string | null;
  status: string;
  status_label: string;
  is_active: boolean;
  category_id: number;
  category: string | null;
  menu_item_id: number | null;
  menu_item: RecipeMenuItem | null;
  current_version: RecipeVersionSummary | null;
  versions_count: number | null;
  archived_at: string | null;
  archive_reason: string | null;
  created_at: string | null;
  can_view_costs: boolean;
}

export interface RecipeIngredientRow {
  id: number;
  stock_item_id: number;
  item: { id: number; sku: string; name: string } | null;
  base_unit: string | null;
  quantity: string;
  unit_id: number;
  unit: string | null;
  base_quantity: string;
  preparation_note: string | null;
  sort_order: number;
}

export interface RecipeStepRow {
  id: number;
  step_number: number;
  instruction: string;
}

export interface RecipeApprovalRow {
  action: string;
  actor: string | null;
  reason: string | null;
  created_at: string | null;
}

export interface RecipeVersionDetail {
  id: number;
  recipe_id: number;
  version_number: number;
  status: string;
  status_label: string;
  yield_quantity: string | null;
  yield_unit_id: number | null;
  yield_unit: string | null;
  portion_count: number | null;
  preparation_minutes: number | null;
  cooking_minutes: number | null;
  notes: string | null;
  contains_allergens: string[];
  allergens_verified: boolean;
  allergen_statement: string;
  dietary_tags: string[];
  vegetarian_status: string;
  vegan_status: string;
  handling_notes: string | null;
  author: { id: number; name: string } | null;
  submitted_by: { id: number; name: string } | null;
  submitted_at: string | null;
  approved_by: { id: number; name: string } | null;
  approved_at: string | null;
  rejected_by: { id: number; name: string } | null;
  rejected_at: string | null;
  rejection_reason: string | null;
  ingredients: RecipeIngredientRow[];
  steps: RecipeStepRow[];
  approvals: RecipeApprovalRow[];
}

export interface RecipeDetail extends Omit<RecipeRow, "current_version"> {
  versions: RecipeVersionSummary[];
  current_version: RecipeVersionDetail | null;
  latest_version: RecipeVersionDetail | null;
  current_cost?: CostEstimate;
  approved_snapshot?: CostSnapshot | null;
}

export interface CostLine {
  stock_item_id: number;
  name: string;
  sku: string;
  quantity: string;
  unit: string | null;
  base_quantity: string;
  base_unit: string | null;
  source: string;
  source_reference: string | null;
  source_unit_cost: string;
  source_unit: string;
  cost_per_base_unit: string;
  line_cost: string;
  currency: string;
}

export interface MissingCostItem {
  stock_item_id: number;
  name?: string;
  reason: string;
}

export interface CostEstimate {
  status: "complete" | "incomplete";
  currency: string;
  batch_cost: string | null;
  portion_count: number | null;
  cost_per_portion: string | null;
  menu_price: string | null;
  margin_amount: string | null;
  margin_percentage: string | null;
  food_cost_percentage: string | null;
  lines: CostLine[];
  missing_items: MissingCostItem[];
  recipe_version_id?: number;
  message?: string;
}

export interface CostSnapshot extends CostEstimate {
  id: number;
  recipe_version_id: number;
  reason: string;
  created_at: string | null;
}

export interface RequirementSource {
  source_type: string;
  reference: string | null;
  menu_item: string;
  portions: number;
  recipe_id: number;
  recipe_reference: string;
  recipe_version_id: number;
  recipe_version_number: number;
  required_base_quantity: string;
}

export interface RequirementLine {
  id: number;
  stock_item_id: number;
  item: { id: number; sku: string; name: string } | null;
  base_unit: string | null;
  location_id: number;
  location: string | null;
  required_base_quantity: string;
  available_quantity: string;
  shortage_quantity: string;
  minimum_quantity: string | null;
  sources: RequirementSource[];
}

export interface RequirementSummaryItem {
  stock_item_id: number;
  name: string;
  sku: string;
  base_unit: string | null;
  required_base_quantity: string;
  total_available: string;
  overall_shortage: string;
}

export interface RequirementSummary {
  confirmed_orders?: number;
  approved_production_jobs?: number;
  items?: number;
  unresolved?: number;
  shortages?: number;
  ingredients?: RequirementSummaryItem[];
}

export interface UnresolvedRequirement {
  source: string;
  reference?: string | null;
  menu_item_id?: number;
  item_name: string;
  quantity: number;
  reason: string;
}

export interface RequirementRun {
  id: number;
  reference: string;
  requested_by: { id: number; name: string } | null;
  window_from: string | null;
  window_to: string | null;
  summary: RequirementSummary;
  unresolved: UnresolvedRequirement[];
  excluded: string[];
  created_at: string | null;
  lines?: RequirementLine[];
}

export interface IssueRow {
  id: number;
  production_job_id: number;
  production_job: { id: number; reference: string; status: string } | null;
  recipe_version_id: number;
  recipe_version_number: number | null;
  stock_item_id: number;
  item: { id: number; sku: string; name: string } | null;
  base_unit: string | null;
  stock_location_id: number;
  location: string | null;
  stock_batch_id: number | null;
  batch: string | null;
  quantity: string;
  unit_id: number;
  unit: string | null;
  base_quantity: string;
  movement_reference: string | null;
  issued_by: { id: number; name: string } | null;
  notes: string | null;
  created_at: string | null;
}

export interface CatalogueStockItem {
  id: number;
  sku: string;
  name: string;
  base_unit: string | null;
  tracks_batches: boolean;
}

export interface CatalogueUnit {
  id: number;
  code: string;
  name: string;
  dimension: string;
  factor_to_base: string | null;
}

export interface CatalogueLocation {
  id: number;
  code: string;
  name: string;
}

export interface RecipeCatalogue {
  categories: RecipeCategory[];
  menu_items: RecipeMenuItem[];
  stock_items: CatalogueStockItem[];
  units: CatalogueUnit[];
  locations: CatalogueLocation[];
}

export interface IssueCatalogue {
  jobs: {
    id: number;
    reference: string;
    status: string;
    source_reference: string | null;
    fulfilment_date: string | null;
    items: { id: number; item_name: string; quantity: number }[];
  }[];
  recipes: {
    id: number;
    reference: string;
    name: string;
    menu_item: { id: number; name: string } | null;
    version: {
      id: number;
      version_number: number;
      portion_count: number | null;
      ingredients: {
        stock_item_id: number;
        name: string | null;
        base_unit: string | null;
        base_unit_id: number | null;
        tracks_batches: boolean;
        quantity: string;
        unit: string | null;
        unit_id: number;
        base_quantity: string;
      }[];
    } | null;
  }[];
  locations: CatalogueLocation[];
  units: CatalogueUnit[];
}

export interface BatchOption {
  id: number;
  batch_reference: string;
  remaining_quantity: string;
  expiry_date: string | null;
}

export type { PageMeta };

export const ALLERGENS = [
  "celery", "cereals_containing_gluten", "crustaceans", "eggs", "fish",
  "lupin", "milk", "molluscs", "mustard", "nuts", "peanuts",
  "sesame", "soya", "sulphites",
] as const;

export const DIETARY_TAGS = [
  "vegetarian", "vegan", "gluten_free", "dairy_free", "nut_free",
  "halal", "kosher", "low_sugar",
] as const;

export const RECIPE_STATUSES = ["draft", "submitted", "approved", "rejected", "archived"] as const;

export function recipeStatusTone(status: string | null | undefined): Tone {
  switch (status) {
    case "approved":
      return "success";
    case "submitted":
      return "warning";
    case "rejected":
      return "danger";
    case "archived":
      return "neutral";
    default:
      return "info";
  }
}

export function versionStatusTone(status: string | null | undefined): Tone {
  return recipeStatusTone(status);
}

export function costStatusTone(status: string | null | undefined): Tone {
  return status === "complete" ? "success" : "warning";
}

export function label(value: string | null | undefined): string {
  if (!value) return "—";
  return value
    .split("_")
    .map((part) => part.charAt(0).toUpperCase() + part.slice(1))
    .join(" ");
}

export function pagedMeta(meta: PageMeta | null): PageMeta | null {
  return meta;
}
