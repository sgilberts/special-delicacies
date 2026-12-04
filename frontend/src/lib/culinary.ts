// AI Culinary Intelligence — shared types, API calls and the offline cache.
//
// The workspace is served by the application's own local knowledge base. The
// browser cache here is what makes a previously loaded recommendation or recipe
// readable while the connection is down; it never invents content.

import api from "./api";

export interface CulinaryLocation {
  configured: boolean;
  city: string | null;
  country: string | null;
  address: string | null;
  latitude: string | null;
  longitude: string | null;
  label: string | null;
  source: string;
  note: string;
}

export interface CulinaryCuisine {
  slug: string;
  label: string;
  region: string;
  local_for: string[];
  local: boolean;
  dishes: number;
}

export interface CulinaryProvider {
  name: string;
  label: string;
  status: string;
  external: boolean;
  research: { external_enabled: boolean; provider: string; note: string };
}

export interface CulinaryContext {
  generated_at: string;
  location: CulinaryLocation;
  cuisines: CulinaryCuisine[];
  meal_types: string[];
  occasions: string[];
  dietary: string[];
  provider: CulinaryProvider;
  knowledge_base: { dishes: number; cuisines: number; source: string; editable: boolean };
  menu_grounding: { menu_items_considered: number; on_menu_matches?: number; note: string };
  notes: string[];
}

export interface NutritionEstimate {
  status: string;
  calories_kcal?: number;
  protein_g?: number;
  carbohydrate_g?: number;
  fat_g?: number;
}

export interface CulinaryDish {
  slug: string;
  name: string;
  cuisine: string;
  cuisine_label: string;
  region: string;
  description: string;
  meal_types: string[];
  occasions: string[];
  dietary: string[];
  allergens: string[];
  servings: number;
  prep_minutes: number;
  cook_minutes: number;
  total_minutes: number;
  menu_category: string;
  local: boolean;
  on_menu: boolean;
  nutrition_estimate: NutritionEstimate;
  verification_required: boolean;
}

export interface CulinaryIngredient {
  item: string;
  quantity: string;
  note: string;
}

export interface CulinaryRecipeDetail {
  ingredients: CulinaryIngredient[];
  equipment: string[];
  steps: string[];
  cooking_method: string;
  plating: string;
  accompaniments: string[];
  storage: string;
  variations: string[];
  nutrition_estimate: NutritionEstimate;
  sources: { label: string; type: string; note: string }[];
  verification_required: boolean;
}

export interface CulinaryRecipe extends CulinaryDish {
  base_servings?: number;
  scale_factor?: number;
  scaling_note?: string;
  full: CulinaryRecipeDetail;
}

export interface CulinaryRecommendations {
  generated_at: string;
  location: CulinaryLocation;
  filters: Record<string, unknown>;
  dishes: CulinaryDish[];
  menu_grounding: { menu_items_considered: number; on_menu_matches: number; note: string };
  provider: CulinaryProvider;
  basis: string[];
  limitations: string[];
  sources: { type: string; description: string }[];
}

export interface CulinaryAnswerSection {
  heading: string;
  body?: string;
  lines?: string[];
  steps?: string[];
  ingredients?: CulinaryIngredient[];
}

export interface CulinaryAnswer {
  reference: string;
  status: "answered" | "not_found" | "needs_location" | "unsupported";
  question: string;
  provider: CulinaryProvider;
  generated_from: string;
  duration_ms: number;
  created_at: string | null;
  summary: string;
  sections: CulinaryAnswerSection[];
  follow_ups: string[];
  dish?: CulinaryDish;
  dishes?: CulinaryDish[];
  limitations?: string[];
}

export interface RecommendationFilters {
  query?: string;
  cuisine?: string;
  meal_type?: string;
  occasion?: string;
  dietary?: string;
  local_only?: boolean;
}

export interface AskPayload {
  question: string;
  history: { role: "user" | "assistant"; text: string }[];
  context: { dishes: { slug: string; name: string }[] };
}

export interface CachedResult<T> {
  data: T;
  offline: boolean;
  cachedAt?: string;
}

const CACHE_PREFIX = "sd_culinary_";

function readCache<T>(key: string): { data: T; cachedAt: string } | null {
  try {
    const raw = localStorage.getItem(CACHE_PREFIX + key);
    if (!raw) return null;
    const parsed = JSON.parse(raw) as { data: T; cachedAt: string };
    return parsed?.data ? parsed : null;
  } catch {
    return null;
  }
}

function writeCache<T>(key: string, data: T): void {
  try {
    localStorage.setItem(CACHE_PREFIX + key, JSON.stringify({ data, cachedAt: new Date().toISOString() }));
  } catch {
    // Storage may be full or unavailable; the live response still renders.
  }
}

/**
 * Read from the API and refresh the cache. When the request fails, the last
 * successful response is returned and flagged `offline` so the interface can
 * say exactly where the content came from.
 */
async function readWithCache<T>(key: string, load: () => Promise<T>): Promise<CachedResult<T>> {
  try {
    const data = await load();
    writeCache(key, data);
    return { data, offline: false };
  } catch (error) {
    const cached = readCache<T>(key);
    if (cached) return { data: cached.data, offline: true, cachedAt: cached.cachedAt };
    throw error;
  }
}

function filtersKey(filters: RecommendationFilters): string {
  return ["recs", filters.query ?? "", filters.cuisine ?? "", filters.meal_type ?? "", filters.occasion ?? "", filters.dietary ?? "", filters.local_only ? "1" : "0"].join("|");
}

export function fetchCulinaryContext(): Promise<CachedResult<CulinaryContext>> {
  return readWithCache("context", async () => {
    const response = await api.get<{ data: CulinaryContext }>("/admin/intelligence/culinary/context");
    return response.data.data;
  });
}

export function fetchRecommendations(filters: RecommendationFilters): Promise<CachedResult<CulinaryRecommendations>> {
  return readWithCache(filtersKey(filters), async () => {
    const params: Record<string, string | boolean> = {};
    if (filters.query) params.query = filters.query;
    if (filters.cuisine) params.cuisine = filters.cuisine;
    if (filters.meal_type) params.meal_type = filters.meal_type;
    if (filters.occasion) params.occasion = filters.occasion;
    if (filters.dietary) params.dietary = filters.dietary;
    if (filters.local_only) params.local_only = true;

    const response = await api.get<{ data: CulinaryRecommendations }>("/admin/intelligence/culinary/recommendations", { params });
    return response.data.data;
  });
}

export function fetchRecipe(slug: string, servings?: number): Promise<CachedResult<CulinaryRecipe>> {
  return readWithCache(`recipe|${slug}|${servings ?? ""}`, async () => {
    const response = await api.get<{ data: CulinaryRecipe }>(`/admin/intelligence/culinary/recipes/${slug}`, {
      params: servings ? { servings } : undefined,
    });
    return response.data.data;
  });
}

export async function askCulinary(payload: AskPayload): Promise<CulinaryAnswer> {
  const response = await api.post<{ data: CulinaryAnswer }>("/admin/intelligence/culinary/ask", payload);
  return response.data.data;
}

export function readCachedConversation(): { question: string; answer: CulinaryAnswer }[] {
  return readCache<{ question: string; answer: CulinaryAnswer }[]>("conversation")?.data ?? [];
}

export function writeCachedConversation(rows: { question: string; answer: CulinaryAnswer }[]): void {
  writeCache("conversation", rows.slice(-10));
}

export const SUGGESTED_PROMPTS = [
  "Suggest a local lunch menu",
  "Give me a recipe for Kung Pao chicken",
  "Which Italian dishes suit a corporate lunch?",
  "Suggest a vegetarian dinner menu",
  "What are the allergens in mapo tofu?",
];

export function titleCase(value: string): string {
  return value.replace(/-/g, " ").replace(/\b\w/g, (character) => character.toUpperCase());
}

export function nutritionLine(estimate: NutritionEstimate): string {
  if (estimate.status !== "estimate") return "Not provided";
  const parts = [
    estimate.calories_kcal !== undefined ? `${estimate.calories_kcal} kcal` : null,
    estimate.protein_g !== undefined ? `${estimate.protein_g} g protein` : null,
    estimate.carbohydrate_g !== undefined ? `${estimate.carbohydrate_g} g carbs` : null,
    estimate.fat_g !== undefined ? `${estimate.fat_g} g fat` : null,
  ].filter(Boolean);

  return parts.length > 0 ? `${parts.join(" · ")} (estimate)` : "Estimate not available";
}
