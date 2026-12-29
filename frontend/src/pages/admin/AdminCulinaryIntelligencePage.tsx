import { useCallback, useEffect, useRef, useState, type FormEvent } from "react";
import { Link } from "react-router-dom";
import { AlertTriangle, ChefHat, MapPin, RefreshCw, Search, Send, Sparkles, Wifi, WifiOff } from "lucide-react";
import { PageHeader, Panel, buttonPrimary, buttonSecondary, inputClass } from "@/components/inventory/InventoryUi";
import { useRestaurantName } from "@/hooks/useRestaurantName";
import CulinaryRecipeCard from "@/components/intelligence/culinary/CulinaryRecipeCard";
import {
  askCulinary,
  fetchCulinaryContext,
  requestCulinaryRecommendations,
  type CulinaryAnswer,
  type CulinaryContext,
  type CulinaryDish,
  type CulinaryHistoryTurn,
} from "@/lib/culinary";

type ConversationMessage = { role: "user" | "assistant"; text: string; answer?: CulinaryAnswer };

const SCOPE_OPTIONS = [
  { value: "any", label: "Any kitchen" },
  { value: "local", label: "Local to the restaurant" },
  { value: "international", label: "International" },
];

function ModeBadge({ mode }: { mode: "online" | "offline" }) {
  return (
    <span
      className={`inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide ${
        mode === "online"
          ? "bg-[var(--accent-bg)] text-[var(--color-accent)]"
          : "bg-[var(--color-surface-secondary)] text-[var(--color-text-secondary)]"
      }`}
    >
      {mode === "online" ? <Wifi className="h-3 w-3" aria-hidden="true" /> : <WifiOff className="h-3 w-3" aria-hidden="true" />}
      {mode === "online" ? "AI + reference" : "Offline reference"}
    </span>
  );
}

export default function AdminCulinaryIntelligencePage() {
  const restaurantName = useRestaurantName();
  const [context, setContext] = useState<CulinaryContext | null>(null);
  const [contextError, setContextError] = useState<string | null>(null);
  const [loadingContext, setLoadingContext] = useState(true);

  const [filters, setFilters] = useState({
    scope: "any",
    cuisine: "",
    meal_type: "",
    occasion: "",
    dietary: "",
    ingredient: "",
    query: "",
  });
  const [result, setResult] = useState<Awaited<ReturnType<typeof requestCulinaryRecommendations>> | null>(null);
  const [loadingResults, setLoadingResults] = useState(false);
  const [resultsError, setResultsError] = useState<string | null>(null);

  const [messages, setMessages] = useState<ConversationMessage[]>([]);
  const [question, setQuestion] = useState("");
  const [asking, setAsking] = useState(false);
  const [askError, setAskError] = useState<string | null>(null);
  const [activeDish, setActiveDish] = useState<CulinaryDish | null>(null);
  const questionRef = useRef<HTMLInputElement | null>(null);

  useEffect(() => {
    document.title = `AI Culinary Intelligence | ${restaurantName} Admin`;
  }, [restaurantName]);

  const loadContext = useCallback(async () => {
    setLoadingContext(true);
    setContextError(null);
    try {
      setContext(await fetchCulinaryContext());
    } catch {
      setContextError("The culinary workspace could not load its configuration. Please retry.");
    } finally {
      setLoadingContext(false);
    }
  }, []);

  useEffect(() => {
    void loadContext();
  }, [loadContext]);

  async function recommend(event?: FormEvent) {
    event?.preventDefault();
    if (loadingResults) return;
    setLoadingResults(true);
    setResultsError(null);
    try {
      setResult(
        await requestCulinaryRecommendations({
          scope: filters.scope as "local" | "international" | "any",
          cuisine: filters.cuisine || undefined,
          meal_type: filters.meal_type || undefined,
          occasion: filters.occasion || undefined,
          dietary: filters.dietary || undefined,
          ingredient: filters.ingredient || undefined,
          query: filters.query || undefined,
          count: 3,
        }),
      );
    } catch {
      setResultsError("Recommendations could not be generated. Please retry.");
    } finally {
      setLoadingResults(false);
    }
  }

  async function submitQuestion(event?: FormEvent, preset?: string) {
    event?.preventDefault();
    const text = (preset ?? question).trim();
    if (text.length < 3 || asking) return;

    setAskError(null);
    setAsking(true);
    setQuestion("");

    const history: CulinaryHistoryTurn[] = messages.map((message) => ({
      role: message.role,
      content: message.text,
      dish_ids: message.answer?.dish_ids ?? [],
    }));

    setMessages((current) => [...current, { role: "user", text }]);

    try {
      const answer = await askCulinary({
        question: text,
        dish_id: activeDish?.id,
        cuisine: filters.cuisine || undefined,
        meal_type: filters.meal_type || undefined,
        history,
      });
      setMessages((current) => [...current, { role: "assistant", text: answer.answer, answer }]);
      setActiveDish(null);
    } catch {
      setAskError("The assistant could not answer that question. Please retry.");
    } finally {
      setAsking(false);
    }
  }

  function askAboutDish(dish: CulinaryDish) {
    setActiveDish(dish);
    setQuestion(`Give me the full recipe for ${dish.name}`);
    questionRef.current?.focus();
    document.getElementById("culinary-ask")?.scrollIntoView({ behavior: "smooth", block: "start" });
  }

  if (loadingContext) {
    return <Panel><p className="text-sm text-[var(--color-text-secondary)]">Loading the culinary workspace…</p></Panel>;
  }

  if (contextError || !context) {
    return (
      <Panel>
        <div className="flex items-start gap-3">
          <AlertTriangle className="mt-0.5 h-5 w-5 shrink-0 text-[var(--color-warning)]" aria-hidden="true" />
          <div>
            <p className="text-sm font-bold text-[var(--color-text)]">Culinary workspace unavailable</p>
            <p className="mt-1 text-sm text-[var(--color-text-secondary)]">{contextError}</p>
            <button type="button" onClick={() => void loadContext()} className={`${buttonSecondary} mt-3`}>
              <RefreshCw className="h-4 w-4" aria-hidden="true" /> Retry
            </button>
          </div>
        </div>
      </Panel>
    );
  }

  return (
    <div className="mx-auto max-w-6xl space-y-5">
      <PageHeader
        title="AI Culinary Intelligence"
        subtitle="Local and international menu research, recipe guidance and a culinary assistant."
        actions={
          <div className="flex flex-wrap items-center gap-2">
            <ModeBadge mode={context.provider.mode} />
            <span className="inline-flex items-center gap-1.5 rounded-full border border-[var(--color-border)] px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">
              <MapPin className="h-3 w-3" aria-hidden="true" />
              {context.location.label ?? "Locality not set"}
            </span>
          </div>
        }
      />

      {!context.location.configured ? (
        <Panel>
          <div className="flex items-start gap-3">
            <AlertTriangle className="mt-0.5 h-5 w-5 shrink-0 text-[var(--color-warning)]" aria-hidden="true" />
            <div className="min-w-0">
              <p className="text-sm font-bold text-[var(--color-text)]">The restaurant locality is not configured</p>
              <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
                {context.location.note} Local recommendations stay ungrounded until it is set — the workspace will not
                invent a location.
              </p>
              <Link to="/admin/settings" className="mt-2 inline-flex text-sm font-bold text-[var(--color-accent)] no-underline hover:underline">
                Open Restaurant Settings
              </Link>
            </div>
          </div>
        </Panel>
      ) : null}

      {/* Recommendation request */}
      <Panel>
        <form onSubmit={recommend} className="space-y-3">
          <div className="flex items-center gap-2">
            <Search className="h-4 w-4 text-[var(--color-accent)]" aria-hidden="true" />
            <h2 className="text-sm font-bold text-[var(--color-text)]">Research a menu</h2>
          </div>

          <div className="grid gap-2.5 sm:grid-cols-2 lg:grid-cols-4">
            <label className="sd-field">
              <span className="sd-field-label">Where</span>
              <select
                className="sd-select"
                value={filters.scope}
                onChange={(event) => setFilters({ ...filters, scope: event.target.value })}
              >
                {SCOPE_OPTIONS.map((option) => (
                  <option key={option.value} value={option.value}>{option.label}</option>
                ))}
              </select>
            </label>

            <label className="sd-field">
              <span className="sd-field-label">Cuisine</span>
              <select
                className="sd-select"
                value={filters.cuisine}
                onChange={(event) => setFilters({ ...filters, cuisine: event.target.value })}
              >
                <option value="">Any cuisine</option>
                {context.cuisines.map((cuisine) => (
                  <option key={cuisine} value={cuisine}>{cuisine}</option>
                ))}
              </select>
            </label>

            <label className="sd-field">
              <span className="sd-field-label">Meal</span>
              <select
                className="sd-select"
                value={filters.meal_type}
                onChange={(event) => setFilters({ ...filters, meal_type: event.target.value })}
              >
                <option value="">Any meal</option>
                {context.meal_types.map((meal) => (
                  <option key={meal} value={meal}>{meal}</option>
                ))}
              </select>
            </label>

            <label className="sd-field">
              <span className="sd-field-label">Dietary</span>
              <select
                className="sd-select"
                value={filters.dietary}
                onChange={(event) => setFilters({ ...filters, dietary: event.target.value })}
              >
                <option value="">Any diet</option>
                {context.dietary.map((diet) => (
                  <option key={diet} value={diet}>{diet}</option>
                ))}
              </select>
            </label>
          </div>

          <div className="grid gap-2.5 sm:grid-cols-3">
            <label className="sd-field">
              <span className="sd-field-label">Occasion</span>
              <select
                className="sd-select"
                value={filters.occasion}
                onChange={(event) => setFilters({ ...filters, occasion: event.target.value })}
              >
                <option value="">Any occasion</option>
                {context.occasions.map((occasion) => (
                  <option key={occasion} value={occasion}>{occasion}</option>
                ))}
              </select>
            </label>

            <label className="sd-field">
              <span className="sd-field-label">Ingredient</span>
              <input
                className={inputClass}
                value={filters.ingredient}
                onChange={(event) => setFilters({ ...filters, ingredient: event.target.value })}
                placeholder="e.g. plantain, chickpea"
              />
            </label>

            <label className="sd-field">
              <span className="sd-field-label">Keyword</span>
              <input
                className={inputClass}
                value={filters.query}
                onChange={(event) => setFilters({ ...filters, query: event.target.value })}
                placeholder="e.g. one-pot, grill, party"
              />
            </label>
          </div>

          <div className="flex flex-wrap items-center justify-between gap-2">
            <p className="text-[11px] text-[var(--color-text-secondary)]">
              {context.provider.label}. {context.knowledge_base.recipes} recipes in the offline reference.
            </p>
            <button type="submit" disabled={loadingResults} className={buttonPrimary}>
              {loadingResults ? <RefreshCw className="h-4 w-4 animate-spin" aria-hidden="true" /> : <ChefHat className="h-4 w-4" aria-hidden="true" />}
              {loadingResults ? "Researching…" : "Recommend dishes"}
            </button>
          </div>
        </form>
      </Panel>

      {resultsError ? (
        <Panel><p className="text-sm text-[var(--color-danger)]">{resultsError}</p></Panel>
      ) : null}

      {result ? (
        <div className="space-y-3">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <h2 className="text-sm font-bold text-[var(--color-text)]">
              {result.dishes.length} suggestion{result.dishes.length === 1 ? "" : "s"}
            </h2>
            <ModeBadge mode={result.mode} />
          </div>

          {result.notes.map((note, index) => (
            <p key={index} className="rounded-xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/50 p-3 text-xs text-[var(--color-text-secondary)]">
              {note}
            </p>
          ))}

          {result.dishes.length === 0 ? (
            <Panel>
              <p className="text-sm text-[var(--color-text-secondary)]">
                Nothing in the available reference matches every filter. Broaden the cuisine, meal or dietary choice and try again.
              </p>
            </Panel>
          ) : (
            <div className="grid gap-3 lg:grid-cols-2">
              {result.dishes.map((dish) => (
                <CulinaryRecipeCard key={dish.id} dish={dish} onAsk={askAboutDish} />
              ))}
            </div>
          )}

          <div className="rounded-xl border border-[var(--color-border)] p-3 text-[11px] text-[var(--color-text-secondary)]">
            <p className="font-bold uppercase tracking-wide">Before this reaches a menu</p>
            <ul className="mt-1 list-disc space-y-0.5 pl-4">
              {result.limitations.map((limitation, index) => (
                <li key={index}>{limitation}</li>
              ))}
            </ul>
            <p className="mt-2">{context.capabilities.menu_publishing_note}</p>
          </div>
        </div>
      ) : null}

      {/* Assistant */}
      <div id="culinary-ask">
        <Panel>
          <div className="flex items-center justify-between gap-2">
            <h2 className="flex items-center gap-2 text-sm font-bold text-[var(--color-text)]">
              <Sparkles className="h-4 w-4 text-[var(--color-accent)]" aria-hidden="true" /> Culinary assistant
            </h2>
            {activeDish ? (
              <span className="rounded-full bg-[var(--accent-bg)] px-2.5 py-1 text-[10px] font-bold text-[var(--color-accent)]">
                Context: {activeDish.name}
              </span>
            ) : null}
          </div>

          {messages.length === 0 ? (
            <div className="mt-3 space-y-2">
              <p className="text-xs text-[var(--color-text-secondary)]">Try one of these:</p>
              <div className="flex flex-wrap gap-2">
                {context.suggested_prompts.map((prompt) => (
                  <button
                    key={prompt}
                    type="button"
                    onClick={() => void submitQuestion(undefined, prompt)}
                    disabled={asking}
                    className="rounded-full border border-[var(--color-border)] px-3 py-1.5 text-left text-xs font-semibold text-[var(--color-text)] transition-colors hover:border-[var(--color-accent)] hover:text-[var(--color-accent)] disabled:opacity-60"
                  >
                    {prompt}
                  </button>
                ))}
              </div>
            </div>
          ) : null}

          <div className="mt-3 space-y-3">
            {messages.map((message, index) => (
              <div
                key={index}
                className={`rounded-2xl border p-3.5 ${
                  message.role === "user"
                    ? "ml-auto max-w-[92%] border-[var(--color-accent)]/30 bg-[var(--accent-bg)]"
                    : "border-[var(--color-border)] bg-[var(--color-surface-secondary)]/40"
                }`}
              >
                <p className="text-[10px] font-bold uppercase tracking-[0.14em] text-[var(--color-text-secondary)]">
                  {message.role === "user" ? "You" : "Assistant"}
                </p>
                <p className="mt-1 whitespace-pre-line text-sm leading-relaxed text-[var(--color-text)]">{message.text}</p>

                {message.answer ? (
                  <>
                    {message.answer.sections.map((section) => (
                      <div key={section.heading} className="mt-3">
                        <p className="text-[10px] font-bold uppercase tracking-[0.14em] text-[var(--color-text-secondary)]">{section.heading}</p>
                        <ul className="mt-1 list-disc space-y-1 pl-5 text-sm text-[var(--color-text)]">
                          {section.items.map((item, itemIndex) => (
                            <li key={itemIndex}>{item}</li>
                          ))}
                        </ul>
                      </div>
                    ))}

                    {message.answer.follow_ups.length > 0 ? (
                      <div className="mt-3 flex flex-wrap gap-1.5">
                        {message.answer.follow_ups.map((followUp) => (
                          <button
                            key={followUp}
                            type="button"
                            onClick={() => void submitQuestion(undefined, followUp)}
                            disabled={asking}
                            className="rounded-full border border-[var(--color-border)] bg-[var(--color-surface)] px-2.5 py-1 text-[11px] font-semibold text-[var(--color-text-secondary)] transition-colors hover:border-[var(--color-accent)] hover:text-[var(--color-accent)] disabled:opacity-60"
                          >
                            {followUp}
                          </button>
                        ))}
                      </div>
                    ) : null}

                    <p className="mt-3 text-[10px] text-[var(--color-text-secondary)]">
                      {message.answer.sources.map((source) => source.label).join(" · ")}
                    </p>
                  </>
                ) : null}
              </div>
            ))}
          </div>

          {askError ? <p className="mt-2 text-xs font-semibold text-[var(--color-danger)]">{askError}</p> : null}

          <form onSubmit={submitQuestion} className="mt-3 flex flex-col gap-2 sm:flex-row">
            <input
              ref={questionRef}
              className={inputClass}
              value={question}
              onChange={(event) => setQuestion(event.target.value)}
              placeholder="Ask about a dish, ingredient, substitution, allergen or menu idea…"
              aria-label="Culinary question"
              maxLength={500}
            />
            <button type="submit" disabled={asking || question.trim().length < 3} className={`${buttonPrimary} shrink-0`}>
              {asking ? <RefreshCw className="h-4 w-4 animate-spin" aria-hidden="true" /> : <Send className="h-4 w-4" aria-hidden="true" />}
              {asking ? "Thinking…" : "Ask"}
            </button>
          </form>

          <p className="mt-2 text-[10px] text-[var(--color-text-secondary)]">
            {context.capabilities.external_research_note}
          </p>
        </Panel>
      </div>
    </div>
  );
}
