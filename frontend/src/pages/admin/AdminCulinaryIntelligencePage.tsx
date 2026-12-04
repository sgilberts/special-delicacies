import { useCallback, useEffect, useMemo, useState, type FormEvent } from "react";
import { Link } from "react-router-dom";
import {
  AlertTriangle,
  BookOpen,
  ChefHat,
  Clock,
  MapPin,
  Search,
  Send,
  Sparkles,
  Utensils,
  Wifi,
  WifiOff,
  X,
} from "lucide-react";
import {
  EmptyState,
  ErrorBanner,
  LoadingState,
  Panel,
  StatusPill,
  Tabs,
  buttonPrimary,
  buttonSecondary,
  inputClass,
} from "@/components/inventory/InventoryUi";
import {
  SUGGESTED_PROMPTS,
  askCulinary,
  fetchCulinaryContext,
  fetchRecipe,
  fetchRecommendations,
  nutritionLine,
  readCachedConversation,
  titleCase,
  writeCachedConversation,
  type CulinaryAnswer,
  type CulinaryContext,
  type CulinaryDish,
  type CulinaryRecipe,
  type CulinaryRecommendations,
  type RecommendationFilters,
} from "@/lib/culinary";

type Turn = { question: string; answer: CulinaryAnswer };

/**
 * AI Culinary Intelligence.
 *
 * Menu research and recipes from the application's own culinary reference set,
 * grounded with the restaurant's configured location and existing menu. It is
 * advisory only: nothing here publishes a menu or edits a recipe.
 */
export default function AdminCulinaryIntelligencePage() {
  const [tab, setTab] = useState<"research" | "ask">("research");
  const [context, setContext] = useState<CulinaryContext | null>(null);
  const [contextError, setContextError] = useState("");
  const [contextLoading, setContextLoading] = useState(true);
  const [online, setOnline] = useState(() => (typeof navigator === "undefined" ? true : navigator.onLine));

  const [filters, setFilters] = useState<RecommendationFilters>({});
  const [queryDraft, setQueryDraft] = useState("");
  const [results, setResults] = useState<CulinaryRecommendations | null>(null);
  const [resultsLoading, setResultsLoading] = useState(true);
  const [resultsError, setResultsError] = useState("");
  const [resultsOffline, setResultsOffline] = useState(false);
  const [resultsCachedAt, setResultsCachedAt] = useState<string | undefined>();

  const [selected, setSelected] = useState<CulinaryRecipe | null>(null);
  const [recipeLoading, setRecipeLoading] = useState(false);
  const [recipeError, setRecipeError] = useState("");

  const [turns, setTurns] = useState<Turn[]>(readCachedConversation);
  const [question, setQuestion] = useState("");
  const [asking, setAsking] = useState(false);
  const [askError, setAskError] = useState("");
  const [discussed, setDiscussed] = useState<{ slug: string; name: string }[]>([]);

  useEffect(() => {
    document.title = "AI Culinary Intelligence | Special Delicacies Admin";
  }, []);

  useEffect(() => {
    const goOnline = () => setOnline(true);
    const goOffline = () => setOnline(false);
    window.addEventListener("online", goOnline);
    window.addEventListener("offline", goOffline);
    return () => {
      window.removeEventListener("online", goOnline);
      window.removeEventListener("offline", goOffline);
    };
  }, []);

  // 1: context — location, cuisines and provider status.
  useEffect(() => {
    let active = true;
    setContextLoading(true);
    fetchCulinaryContext()
      .then((result) => {
        if (!active) return;
        setContext(result.data);
        setContextError("");
      })
      .catch(() => {
        if (active) setContextError("The culinary workspace could not load. Check your connection and try again.");
      })
      .finally(() => {
        if (active) setContextLoading(false);
      });

    return () => {
      active = false;
    };
  }, []);

  // 2: recommendations follow the filters.
  useEffect(() => {
    let active = true;
    setResultsLoading(true);
    setResultsError("");
    fetchRecommendations(filters)
      .then((result) => {
        if (!active) return;
        setResults(result.data);
        setResultsOffline(result.offline);
        setResultsCachedAt(result.cachedAt);
      })
      .catch(() => {
        if (!active) setResultsError("Recommendations could not load and nothing is saved on this device yet.");
      })
      .finally(() => {
        if (active) setResultsLoading(false);
      });

    return () => {
      active = false;
    };
  }, [filters]);

  const openRecipe = useCallback(async (slug: string, name: string, servings: number | null = null) => {
    setRecipeLoading(true);
    setRecipeError("");
    // Changing the cover count keeps the open recipe on screen while it reloads.
    setSelected((current) => (current?.slug === slug ? current : null));
    try {
      const result = await fetchRecipe(slug, servings ?? undefined);
      setSelected(result.data);
      setDiscussed((previous) => [{ slug, name }, ...previous.filter((entry) => entry.slug !== slug)].slice(0, 8));
    } catch {
      setRecipeError("That recipe could not be loaded and is not saved on this device.");
    } finally {
      setRecipeLoading(false);
    }
  }, []);

  const submitSearch = (event: FormEvent) => {
    event.preventDefault();
    setFilters((previous) => ({ ...previous, query: queryDraft.trim() || undefined }));
  };

  const send = async (text: string) => {
    const trimmed = text.trim();
    if (!trimmed || asking) return;

    setAsking(true);
    setAskError("");
    setQuestion("");

    const history = turns.flatMap((turn) => [
      { role: "user" as const, text: turn.question },
      { role: "assistant" as const, text: turn.answer.summary },
    ]).slice(-8);

    try {
      const answer = await askCulinary({
        question: trimmed,
        history,
        context: { dishes: discussed.slice(0, 8) },
      });

      const next = [...turns, { question: trimmed, answer }].slice(-10);
      setTurns(next);
      writeCachedConversation(next);

      // Follow-ups resolve against the dishes this conversation just discussed.
      const mentioned = [...(answer.dishes ?? []), ...(answer.dish ? [answer.dish] : [])]
        .map((dish) => ({ slug: dish.slug, name: dish.name }));
      if (mentioned.length > 0) {
        setDiscussed((previous) => {
          const merged = [...mentioned, ...previous];
          const unique = merged.filter((entry, index) => merged.findIndex((other) => other.slug === entry.slug) === index);
          return unique.slice(0, 8);
        });
      }
    } catch {
      setAskError("The culinary assistant could not answer. Previously answered questions below remain available.");
    } finally {
      setAsking(false);
    }
  };

  const cuisineOptions = useMemo(() => context?.cuisines ?? [], [context]);
  const locationConfigured = context?.location.configured ?? false;

  return (
    <div className="mx-auto max-w-6xl space-y-5">
      <header className="flex flex-col gap-3 border-b border-[var(--color-border)] pb-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
          <p className="flex items-center gap-1.5 text-[10px] font-bold uppercase tracking-[0.2em] text-[var(--color-accent)]">
            <Sparkles className="h-3 w-3" /> Intelligence
          </p>
          <h1 className="font-display mt-1 text-2xl font-extrabold tracking-tight text-[var(--color-text)] sm:text-3xl">
            AI Culinary Intelligence
          </h1>
          <p className="mt-1 max-w-2xl text-sm text-[var(--color-text-secondary)]">
            Location-aware menu research, recipes and culinary questions, answered from this application&rsquo;s own reference set.
          </p>
        </div>

        <div className="flex flex-wrap items-center gap-2">
          <StatusPill
            label={online ? "Online" : "Offline"}
            tone={online ? "success" : "warning"}
          />
          <StatusPill label="Local knowledge base" tone="info" />
          {context && (
            <span className="inline-flex items-center gap-1.5 rounded-full border border-[var(--color-border)] bg-[var(--color-surface)] px-2.5 py-1 text-[11px] font-semibold text-[var(--color-text-secondary)]">
              {online ? <Wifi className="h-3 w-3" /> : <WifiOff className="h-3 w-3" />}
              {context.knowledge_base.dishes} reference dishes
            </span>
          )}
        </div>
      </header>

      {contextLoading ? <LoadingState label="Preparing the culinary workspace…" /> : null}
      <ErrorBanner message={contextError} />

      {context && !locationConfigured ? (
        <div className="flex items-start gap-2.5 rounded-2xl border border-amber-400/40 bg-amber-400/10 px-4 py-3 text-sm text-amber-900 dark:text-amber-200">
          <MapPin className="mt-0.5 h-4 w-4 shrink-0" />
          <div>
            <p className="font-bold">Restaurant location not configured</p>
            <p className="mt-0.5 text-xs">
              Local recommendations need the restaurant&rsquo;s city and country. Set them in{" "}
              <Link to="/admin/settings" className="font-bold underline">Restaurant Settings → Restaurant Identity</Link>.
              International cuisines remain available.
            </p>
          </div>
        </div>
      ) : null}

      {context ? (
        <div className="grid gap-2 text-xs sm:grid-cols-3">
          <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2">
            <p className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Location source</p>
            <p className="mt-0.5 font-semibold text-[var(--color-text)]">
              {context.location.label ?? "Not configured"}
            </p>
          </div>
          <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2">
            <p className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Provider</p>
            <p className="mt-0.5 font-semibold text-[var(--color-text)]">{context.provider.label}</p>
          </div>
          <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2">
            <p className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Menu grounding</p>
            <p className="mt-0.5 font-semibold text-[var(--color-text)]">
              {context.menu_grounding.menu_items_considered} existing menu items, read only
            </p>
          </div>
        </div>
      ) : null}

      <Tabs
        tabs={[
          { key: "research" as const, label: "Menu research" },
          { key: "ask" as const, label: "Ask the assistant" },
        ]}
        active={tab}
        onChange={setTab}
      />

      {tab === "research" ? (
        <div className="space-y-4">
          <Panel>
            <form onSubmit={submitSearch} className="grid gap-3 sm:grid-cols-2 lg:grid-cols-6">
              <label className="block text-xs font-semibold text-[var(--color-text-secondary)] lg:col-span-2">
                Search dishes or ingredients
                <input
                  className={`${inputClass} mt-1`}
                  value={queryDraft}
                  onChange={(event) => setQueryDraft(event.target.value)}
                  placeholder="e.g. plantain, tofu, groundnut"
                />
              </label>
              <label className="block text-xs font-semibold text-[var(--color-text-secondary)]">
                Cuisine
                <select
                  className={`${inputClass} mt-1`}
                  value={filters.cuisine ?? ""}
                  onChange={(event) => setFilters((previous) => ({ ...previous, cuisine: event.target.value || undefined }))}
                >
                  <option value="">All cuisines</option>
                  {cuisineOptions.map((cuisine) => (
                    <option key={cuisine.slug} value={cuisine.slug}>
                      {cuisine.label}{cuisine.local ? " (local)" : ""}
                    </option>
                  ))}
                </select>
              </label>
              <label className="block text-xs font-semibold text-[var(--color-text-secondary)]">
                Meal
                <select
                  className={`${inputClass} mt-1`}
                  value={filters.meal_type ?? ""}
                  onChange={(event) => setFilters((previous) => ({ ...previous, meal_type: event.target.value || undefined }))}
                >
                  <option value="">Any meal</option>
                  {(context?.meal_types ?? []).map((meal) => (
                    <option key={meal} value={meal}>{titleCase(meal)}</option>
                  ))}
                </select>
              </label>
              <label className="block text-xs font-semibold text-[var(--color-text-secondary)]">
                Dietary
                <select
                  className={`${inputClass} mt-1`}
                  value={filters.dietary ?? ""}
                  onChange={(event) => setFilters((previous) => ({ ...previous, dietary: event.target.value || undefined }))}
                >
                  <option value="">No preference</option>
                  {(context?.dietary ?? []).map((diet) => (
                    <option key={diet} value={diet}>{titleCase(diet)}</option>
                  ))}
                </select>
              </label>
              <div className="flex items-end gap-2">
                <button type="submit" className={`${buttonPrimary} w-full`}>
                  <Search className="h-4 w-4" /> Search
                </button>
              </div>
            </form>

            <div className="mt-3 flex flex-wrap items-center gap-3 text-xs text-[var(--color-text-secondary)]">
              <label className="inline-flex items-center gap-2 font-semibold">
                <input
                  type="checkbox"
                  checked={filters.local_only ?? false}
                  onChange={(event) => setFilters((previous) => ({ ...previous, local_only: event.target.checked || undefined }))}
                  disabled={!locationConfigured}
                  className="h-4 w-4 rounded border-[var(--color-border)] text-[var(--color-accent)]"
                />
                Local cuisine only
                {!locationConfigured ? " (configure the location first)" : ""}
              </label>
              {resultsOffline ? (
                <span className="inline-flex items-center gap-1.5 font-semibold text-amber-700 dark:text-amber-300">
                  <WifiOff className="h-3.5 w-3.5" /> Showing saved results
                  {resultsCachedAt ? ` from ${new Date(resultsCachedAt).toLocaleString()}` : ""}
                </span>
              ) : null}
            </div>
          </Panel>

          <ErrorBanner message={resultsError} />
          <ErrorBanner message={recipeError} />

          {recipeLoading ? <LoadingState label="Loading the recipe…" /> : null}

          {selected ? (
            <RecipeDetail
              recipe={selected}
              onClose={() => setSelected(null)}
              onServingsChange={(next) => void openRecipe(selected.slug, selected.name, next)}
            />
          ) : null}

          {resultsLoading ? (
            <LoadingState label="Searching the culinary reference set…" />
          ) : results && results.dishes.length > 0 ? (
            <>
              <p className="text-xs text-[var(--color-text-secondary)]">
                {results.dishes.length} dishes · {results.basis[0]} · {results.provider.research.note}
              </p>
              <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                {results.dishes.map((dish) => (
                  <DishCard key={dish.slug} dish={dish} onOpen={() => void openRecipe(dish.slug, dish.name)} />
                ))}
              </div>
              {results.limitations.length > 0 ? (
                <Panel className="border-amber-300 bg-amber-50 dark:border-amber-800 dark:bg-amber-900/20">
                  <p className="flex items-center gap-2 text-xs font-bold uppercase tracking-wider text-amber-900 dark:text-amber-200">
                    <AlertTriangle className="h-4 w-4" /> Before you use these ideas
                  </p>
                  <ul className="mt-1.5 list-disc space-y-1 pl-5 text-xs text-amber-900/90 dark:text-amber-200/90">
                    {results.limitations.map((limitation) => (
                      <li key={limitation}>{limitation}</li>
                    ))}
                  </ul>
                </Panel>
              ) : null}
            </>
          ) : (
            <Panel>
              <EmptyState message="No dish matches those filters. Try another cuisine, meal type or ingredient." />
            </Panel>
          )}
        </div>
      ) : (
        <div className="space-y-4">
          <Panel>
            <p className="text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Suggested questions</p>
            <div className="mt-2 flex flex-wrap gap-2">
              {SUGGESTED_PROMPTS.map((prompt) => (
                <button
                  key={prompt}
                  type="button"
                  onClick={() => void send(prompt)}
                  disabled={asking}
                  className="rounded-full border border-[var(--color-border)] bg-[var(--color-surface-secondary)] px-3 py-1.5 text-xs font-semibold text-[var(--color-text)] transition-colors hover:border-[var(--color-accent)] disabled:opacity-50"
                >
                  {prompt}
                </button>
              ))}
            </div>
          </Panel>

          <ErrorBanner message={askError} />

          <Panel className="space-y-4">
            {turns.length === 0 ? (
              <EmptyState message="Ask about a menu, a recipe, an ingredient substitution or an allergen. Follow-up questions keep the dish you just discussed." />
            ) : (
              <ol className="space-y-4">
                {turns.map((turn, index) => (
                  <li key={`${turn.answer.reference}-${index}`} className="space-y-2">
                    <div className="flex justify-end">
                      <p className="max-w-[85%] rounded-2xl rounded-br-md bg-[var(--color-accent)] px-3.5 py-2 text-sm font-semibold text-[var(--color-on-accent)]">
                        {turn.question}
                      </p>
                    </div>
                    <AnswerBubble answer={turn.answer} onFollowUp={(text) => void send(text)} />
                  </li>
                ))}
              </ol>
            )}

            {asking ? <LoadingState label="Researching the reference set…" /> : null}

            <form
              onSubmit={(event) => {
                event.preventDefault();
                void send(question);
              }}
              className="flex flex-col gap-2 border-t border-[var(--color-border)] pt-3 sm:flex-row"
            >
              <input
                className={inputClass}
                value={question}
                onChange={(event) => setQuestion(event.target.value)}
                placeholder="Ask about a menu, a recipe or a substitution…"
                aria-label="Culinary question"
                disabled={asking}
              />
              <button type="submit" className={buttonPrimary} disabled={asking || question.trim().length < 3}>
                <Send className="h-4 w-4" /> Ask
              </button>
            </form>
            <p className="text-[11px] text-[var(--color-text-secondary)]">
              Answers are advisory and come from the local reference set. They never change the menu, a recipe or an order.
            </p>
          </Panel>
        </div>
      )}
    </div>
  );
}

function DishCard({ dish, onOpen }: { dish: CulinaryDish; onOpen: () => void }) {
  return (
    <article className="flex h-full flex-col rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4 shadow-[var(--shadow-sm)]">
      <div className="flex flex-wrap items-center gap-1.5">
        <StatusPill label={dish.cuisine_label} tone="info" />
        {dish.local ? <StatusPill label="Local" tone="success" /> : null}
        {dish.on_menu ? <StatusPill label="On menu" tone="neutral" /> : null}
      </div>
      <h2 className="font-display mt-2 text-base font-extrabold leading-snug text-[var(--color-text)]">{dish.name}</h2>
      <p className="mt-1 flex-1 text-xs leading-relaxed text-[var(--color-text-secondary)]">{dish.description}</p>
      <dl className="mt-3 grid grid-cols-2 gap-2 text-[11px] text-[var(--color-text-secondary)]">
        <div className="flex items-center gap-1.5">
          <Clock className="h-3.5 w-3.5" /> {dish.total_minutes} min
        </div>
        <div className="flex items-center gap-1.5">
          <Utensils className="h-3.5 w-3.5" /> Serves {dish.servings}
        </div>
      </dl>
      <p className="mt-2 text-[11px] text-[var(--color-text-secondary)]">
        <span className="font-bold">Allergens:</span> {dish.allergens.length > 0 ? dish.allergens.join(", ") : "none declared (confirm with the kitchen)"}
      </p>
      <div className="mt-3">
        <button type="button" onClick={onOpen} className={`${buttonSecondary} w-full`}>
          <BookOpen className="h-4 w-4" /> View recipe
        </button>
      </div>
    </article>
  );
}

function RecipeDetail({
  recipe,
  onClose,
  onServingsChange,
}: {
  recipe: CulinaryRecipe;
  onClose: () => void;
  onServingsChange: (servings: number) => void;
}) {
  const detail = recipe.full;
  const baseServings = recipe.base_servings ?? recipe.servings;
  const scaled = recipe.servings !== baseServings;
  const setServings = (next: number) => {
    const clamped = Math.max(1, Math.min(60, Math.round(next)));
    if (clamped !== recipe.servings) onServingsChange(clamped);
  };

  return (
    <Panel className="space-y-4">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <div className="flex flex-wrap items-center gap-1.5">
            <StatusPill label={recipe.cuisine_label} tone="info" />
            {recipe.local ? <StatusPill label="Local" tone="success" /> : null}
            {recipe.on_menu ? <StatusPill label="On menu" tone="neutral" /> : null}
            {detail.verification_required ? <StatusPill label="Kitchen verification required" tone="warning" /> : null}
          </div>
          <h2 className="font-display mt-2 text-xl font-extrabold text-[var(--color-text)]">{recipe.name}</h2>
          <p className="mt-1 text-sm text-[var(--color-text-secondary)]">{recipe.description}</p>
        </div>
        <button
          type="button"
          onClick={onClose}
          className="grid h-9 w-9 place-items-center rounded-full border border-[var(--color-border)] text-[var(--color-text-secondary)] hover:text-[var(--color-text)]"
          aria-label="Close recipe"
        >
          <X className="h-4 w-4" />
        </button>
      </div>

      <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/60 p-3">
        <div className="flex items-center gap-2">
          <Utensils className="h-4 w-4 text-[var(--color-accent)]" />
          <p className="text-xs font-bold text-[var(--color-text)]">Scale for servings</p>
        </div>
        <div className="flex items-center gap-2">
          <button
            type="button"
            onClick={() => setServings(recipe.servings - 1)}
            className="grid h-8 w-8 place-items-center rounded-full border border-[var(--color-border)] text-sm font-bold text-[var(--color-text)] hover:border-[var(--color-accent)]"
            aria-label="Decrease servings"
          >
            −
          </button>
          <input
            type="number"
            min={1}
            max={60}
            value={recipe.servings}
            onChange={(event) => setServings(Number(event.target.value))}
            className="w-16 rounded-lg border border-[var(--color-border)] bg-[var(--color-background)] px-2 py-1.5 text-center text-sm font-bold text-[var(--color-text)] focus:outline-none focus:ring-2 focus:ring-[var(--color-focus-ring)]"
            aria-label="Servings"
          />
          <button
            type="button"
            onClick={() => setServings(recipe.servings + 1)}
            className="grid h-8 w-8 place-items-center rounded-full border border-[var(--color-border)] text-sm font-bold text-[var(--color-text)] hover:border-[var(--color-accent)]"
            aria-label="Increase servings"
          >
            +
          </button>
          {scaled ? (
            <button
              type="button"
              onClick={() => setServings(baseServings)}
              className="rounded-full border border-[var(--color-border)] px-2.5 py-1 text-[11px] font-semibold text-[var(--color-text-secondary)] hover:text-[var(--color-text)]"
            >
              Reset to {baseServings}
            </button>
          ) : null}
        </div>
      </div>
      <p className="text-[11px] text-[var(--color-text-secondary)]" aria-live="polite">
        {recipe.scaling_note ?? `Reference quantities for ${baseServings} servings.`}
      </p>

      <div className="grid gap-2 text-xs sm:grid-cols-4">
        <Metric label="Servings" value={String(recipe.servings)} />
        <Metric label="Prep" value={`${recipe.prep_minutes} min`} />
        <Metric label="Cook" value={`${recipe.cook_minutes} min`} />
        <Metric label="Category" value={recipe.menu_category} />
      </div>

      <div className="grid gap-4 lg:grid-cols-2">
        <div>
          <h3 className="text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Ingredients</h3>
          <div className="mt-2 overflow-x-auto rounded-xl border border-[var(--color-border)]">
            <table className="w-full min-w-[320px] text-left text-xs">
              <thead className="bg-[var(--color-surface-secondary)] text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                <tr>
                  <th className="px-3 py-2">Ingredient</th>
                  <th className="px-3 py-2">Quantity</th>
                  <th className="px-3 py-2">Note</th>
                </tr>
              </thead>
              <tbody>
                {detail.ingredients.map((ingredient) => (
                  <tr key={ingredient.item} className="border-t border-[var(--color-border)]">
                    <td className="px-3 py-2 font-semibold text-[var(--color-text)]">{ingredient.item}</td>
                    <td className="px-3 py-2 text-[var(--color-text)]">{ingredient.quantity}</td>
                    <td className="px-3 py-2 text-[var(--color-text-secondary)]">{ingredient.note || "—"}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>

          <h3 className="mt-4 text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Equipment</h3>
          <ul className="mt-1.5 list-disc space-y-1 pl-5 text-xs text-[var(--color-text)]">
            {detail.equipment.map((item) => <li key={item}>{item}</li>)}
          </ul>
        </div>

        <div>
          <h3 className="text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
            Method · {detail.cooking_method}
          </h3>
          <ol className="mt-2 space-y-2 text-xs text-[var(--color-text)]">
            {detail.steps.map((step, index) => (
              <li key={step} className="flex gap-2">
                <span
                  className="mt-0.5 grid h-5 w-5 shrink-0 place-items-center rounded-full text-[10px] font-bold"
                  style={{ background: "var(--accent-bg)", color: "var(--color-accent)" }}
                  aria-hidden="true"
                >
                  {index + 1}
                </span>
                <span className="leading-relaxed">{step}</span>
              </li>
            ))}
          </ol>
        </div>
      </div>

      <div className="grid gap-3 text-xs sm:grid-cols-2">
        <div className="rounded-xl border border-[var(--color-border)] p-3">
          <p className="font-bold text-[var(--color-text)]">Plating</p>
          <p className="mt-1 text-[var(--color-text-secondary)]">{detail.plating}</p>
          <p className="mt-2 font-bold text-[var(--color-text)]">Accompaniments</p>
          <p className="mt-1 text-[var(--color-text-secondary)]">{detail.accompaniments.join(", ")}</p>
        </div>
        <div className="rounded-xl border border-[var(--color-border)] p-3">
          <p className="font-bold text-[var(--color-text)]">Storage</p>
          <p className="mt-1 text-[var(--color-text-secondary)]">{detail.storage}</p>
          <p className="mt-2 font-bold text-[var(--color-text)]">Nutrition</p>
          <p className="mt-1 text-[var(--color-text-secondary)]">{nutritionLine(detail.nutrition_estimate)} — confirm with the kitchen.</p>
        </div>
      </div>

      <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/60 p-3 text-xs">
        <p className="font-bold text-[var(--color-text)]">Variations</p>
        <ul className="mt-1 list-disc space-y-1 pl-5 text-[var(--color-text-secondary)]">
          {detail.variations.map((variation) => <li key={variation}>{variation}</li>)}
        </ul>
        <p className="mt-3 font-bold text-[var(--color-text)]">References</p>
        <ul className="mt-1 space-y-1 text-[var(--color-text-secondary)]">
          {detail.sources.map((source) => (
            <li key={source.label}>
              {source.label} — {source.note}
            </li>
          ))}
        </ul>
        <p className="mt-2 text-[11px] text-[var(--color-text-secondary)]">
          Allergens: {recipe.allergens.length > 0 ? recipe.allergens.join(", ") : "none declared"}. Confirm ingredients and cross-contamination before service.
        </p>
      </div>
    </Panel>
  );
}

function Metric({ label, value }: { label: string; value: string }) {
  return (
    <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)] px-3 py-2">
      <p className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">{label}</p>
      <p className="mt-0.5 text-sm font-semibold text-[var(--color-text)]">{value}</p>
    </div>
  );
}

function AnswerBubble({ answer, onFollowUp }: { answer: CulinaryAnswer; onFollowUp: (text: string) => void }) {
  return (
    <div className="rounded-2xl rounded-bl-md border border-[var(--color-border)] bg-[var(--color-surface)] p-3.5">
      <div className="flex flex-wrap items-center gap-1.5">
        <ChefHat className="h-4 w-4 text-[var(--color-accent)]" aria-hidden="true" />
        <p className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
          {answer.status === "answered" ? "Culinary reference" : titleCase(answer.status)}
        </p>
        <StatusPill label="Local knowledge base" tone="info" />
      </div>
      <p className="mt-2 text-sm font-semibold leading-relaxed text-[var(--color-text)]">{answer.summary}</p>

      {answer.sections.map((section) => (
        <div key={section.heading} className="mt-3">
          <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">{section.heading}</p>
          {section.body ? <p className="mt-1 text-xs leading-relaxed text-[var(--color-text)]">{section.body}</p> : null}
          {section.lines?.length ? (
            <ul className="mt-1 list-disc space-y-1 pl-5 text-xs leading-relaxed text-[var(--color-text)]">
              {section.lines.map((line) => <li key={line}>{line}</li>)}
            </ul>
          ) : null}
          {section.steps?.length ? (
            <ol className="mt-1 list-decimal space-y-1 pl-5 text-xs leading-relaxed text-[var(--color-text)]">
              {section.steps.map((step) => <li key={step}>{step}</li>)}
            </ol>
          ) : null}
          {section.ingredients?.length ? (
            <div className="mt-1.5 overflow-x-auto rounded-lg border border-[var(--color-border)]">
              <table className="w-full min-w-[280px] text-left text-[11px]">
                <thead className="bg-[var(--color-surface-secondary)] text-[9px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                  <tr>
                    <th className="px-2.5 py-1.5">Ingredient</th>
                    <th className="px-2.5 py-1.5">Quantity</th>
                    <th className="px-2.5 py-1.5">Note</th>
                  </tr>
                </thead>
                <tbody>
                  {section.ingredients.map((ingredient) => (
                    <tr key={ingredient.item} className="border-t border-[var(--color-border)]">
                      <td className="px-2.5 py-1.5 font-semibold text-[var(--color-text)]">{ingredient.item}</td>
                      <td className="px-2.5 py-1.5 text-[var(--color-text)]">{ingredient.quantity}</td>
                      <td className="px-2.5 py-1.5 text-[var(--color-text-secondary)]">{ingredient.note || "—"}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ) : null}
        </div>
      ))}

      {answer.limitations?.length ? (
        <p className="mt-2 text-[11px] text-[var(--color-text-secondary)]">{answer.limitations.join(" ")}</p>
      ) : null}

      {answer.follow_ups.length > 0 ? (
        <div className="mt-3 flex flex-wrap gap-1.5">
          {answer.follow_ups.slice(0, 3).map((followUp) => (
            <button
              key={followUp}
              type="button"
              onClick={() => onFollowUp(followUp)}
              className="rounded-full border border-[var(--color-border)] px-2.5 py-1 text-[11px] font-semibold text-[var(--color-text-secondary)] transition-colors hover:border-[var(--color-accent)] hover:text-[var(--color-text)]"
            >
              {followUp}
            </button>
          ))}
        </div>
      ) : null}
    </div>
  );
}
