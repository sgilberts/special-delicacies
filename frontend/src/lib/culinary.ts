import api from "./api";

/**
 * AI Culinary Intelligence types and calls.
 *
 * Every response says which source produced it (`mode`), so the workspace can
 * label AI-generated and offline-reference content honestly. Nothing here is
 * written to the public menu: dishes arrive as unverified drafts.
 */

export interface CulinaryLocation {
  city: string | null;
  country: string | null;
  address: string | null;
  latitude: string | null;
  longitude: string | null;
  configured: boolean;
  label: string | null;
  source: string;
  note: string;
}

export interface CulinaryProvider {
  mode: "online" | "offline";
  configured: boolean;
  label: string;
  model: string | null;
  external_research: boolean;
}

export interface CulinarySource {
  type: string;
  label: string;
}

export interface CulinaryIngredient {
  item: string;
  quantity: string;
  /** The reference quantity, present only when the recipe has been rescaled. */
  reference_quantity?: string;
}

export interface CulinarySubstitution {
  ingredient: string;
  alternatives: string[];
  note: string;
}

export interface CulinaryDish {
  id: string;
  name: string;
  cuisine: string;
  region: string;
  local: boolean;
  description: string;
  servings: number;
  prep_minutes: number;
  cook_minutes: number;
  total_minutes: number;
  equipment: string[];
  ingredients: CulinaryIngredient[];
  steps: string[];
  method: string;
  plating: string;
  accompaniments: string[];
  storage: string;
  allergens: string[];
  allergen_note: string;
  nutrition: { status?: string; note?: string; per_serving?: Record<string, string> } | null;
  menu_category: string;
  variations: string[];
  substitutions: CulinarySubstitution[];
  dietary: string[];
  meal_types: string[];
  occasions: string[];
  origin: "offline_knowledge_base" | "ai_generated";
  verified: boolean;
  approval: string;
  verification: string;
  locality: string | null;
  sources: CulinarySource[];
  /** Serving-size scaling, present on a reference recipe fetched on its own. */
  base_servings?: number;
  scale_factor?: number;
  scaling_note?: string;
}

export interface CulinaryContext {
  location: CulinaryLocation;
  provider: CulinaryProvider;
  cuisines: string[];
  meal_types: string[];
  occasions: string[];
  dietary: string[];
  knowledge_base: { recipes: number; updated_at: string | null; label: string };
  menu_grounding: string[];
  suggested_prompts: string[];
  capabilities: {
    external_research: boolean;
    external_research_note: string;
    menu_publishing: boolean;
    menu_publishing_note: string;
  };
}

export interface CulinaryRecommendation {
  mode: "online" | "offline";
  location: CulinaryLocation;
  provider: CulinaryProvider;
  filters: Record<string, string>;
  dishes: CulinaryDish[];
  sources: CulinarySource[];
  notes: string[];
  limitations: string[];
}

export interface CulinaryAnswerSection {
  heading: string;
  items: string[];
}

export interface CulinaryAnswer {
  mode: "online" | "offline";
  provider: CulinaryProvider;
  location: CulinaryLocation;
  question: string;
  answer: string;
  sections: CulinaryAnswerSection[];
  dishes: CulinaryDish[];
  dish_ids: string[];
  follow_ups: string[];
  sources: CulinarySource[];
  notes: string[];
  limitations: string[];
}

export interface CulinaryHistoryTurn {
  role: "user" | "assistant";
  content: string;
  dish_ids?: string[];
}

export async function fetchCulinaryContext(): Promise<CulinaryContext> {
  const response = await api.get<{ data: CulinaryContext }>("/admin/intelligence/culinary/context");
  return response.data.data;
}

export async function requestCulinaryRecommendations(input: {
  cuisine?: string;
  meal_type?: string;
  occasion?: string;
  dietary?: string;
  ingredient?: string;
  scope?: "local" | "international" | "any";
  query?: string;
  count?: number;
}): Promise<CulinaryRecommendation> {
  const response = await api.post<{ data: CulinaryRecommendation }>("/admin/intelligence/culinary/recommend", input);
  return response.data.data;
}

/**
 * One reference recipe, rescaled by the backend to the requested cover count.
 * Omit `servings` for the reference quantities.
 */
export async function fetchCulinaryRecipe(id: string, servings?: number): Promise<CulinaryDish> {
  const response = await api.get<{ data: CulinaryDish }>(
    `/admin/intelligence/culinary/recipes/${encodeURIComponent(id)}`,
    { params: servings === undefined ? undefined : { servings } },
  );
  return response.data.data;
}

export async function askCulinary(input: {
  question: string;
  dish_id?: string;
  cuisine?: string;
  meal_type?: string;
  history?: CulinaryHistoryTurn[];
}): Promise<CulinaryAnswer> {
  const response = await api.post<{ data: CulinaryAnswer }>("/admin/intelligence/culinary/ask", input);
  return response.data.data;
}
