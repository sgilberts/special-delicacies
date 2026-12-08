import { useCallback, useEffect, useState } from "react";
import { Bot, Loader2, Send, ShieldCheck } from "lucide-react";
import api from "@/lib/api";
import { apiMessage } from "@/lib/inventory";
import {
  EmptyState,
  ErrorBanner,
  LoadingState,
  PageHeader,
  Panel,
  StatusPill,
  buttonPrimary,
  inputClass,
} from "@/components/inventory/InventoryUi";
import { Metric } from "@/components/intelligence/IntelligenceUi";
import { formatDateTime, type AssistantAnswer, type AssistantStatus } from "@/lib/intelligence";

interface HistoryRow {
  reference: string;
  question: string;
  tool: string | null;
  status: string;
  answer: string | null;
  created_at: string | null;
}

// Phase 27 — management assistant. Every answer comes from an allowlisted
// backend reporting tool under the signed-in user's own permissions.

export default function AdminIntelligenceAssistantPage() {
  const [status, setStatus] = useState<AssistantStatus | null>(null);
  const [history, setHistory] = useState<HistoryRow[]>([]);
  const [question, setQuestion] = useState("");
  const [answer, setAnswer] = useState<AssistantAnswer | null>(null);
  const [loading, setLoading] = useState(true);
  const [asking, setAsking] = useState(false);
  const [error, setError] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const [statusResponse, historyResponse] = await Promise.all([
        api.get("/admin/intelligence/assistant/status"),
        api.get("/admin/intelligence/assistant/history"),
      ]);
      setStatus(statusResponse.data.data ?? null);
      setHistory(historyResponse.data.data?.rows ?? []);
    } catch (cause) {
      setError(apiMessage(cause, "The assistant could not be prepared."));
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  const askQuestion = async (raw: string) => {
    const trimmed = raw.trim();
    if (trimmed.length < 3) return;
    setAsking(true);
    setError("");
    try {
      // The previous answer is carried as context so a follow-up ("explain
      // that", "compare with last week") reuses the same approved tool. The
      // backend re-checks the permission before running it again.
      const previousContext = answer?.tool
        ? [{
            role: "assistant" as const,
            content: answer.answer,
            tool: answer.tool,
            question: answer.question,
            period: answer.period,
            figures: answer.figures,
          }]
        : undefined;

      const response = await api.post("/admin/intelligence/assistant/ask", { question: trimmed, history: previousContext });
      setAnswer(response.data.data ?? null);
      const historyResponse = await api.get("/admin/intelligence/assistant/history");
      setHistory(historyResponse.data.data?.rows ?? []);
    } catch (cause) {
      setError(apiMessage(cause, "The question could not be answered."));
    } finally {
      setAsking(false);
    }
  };

  const ask = async (event: React.FormEvent) => {
    event.preventDefault();
    await askQuestion(question);
  };

  const canFollowUp = Boolean(answer?.tool) && (answer?.status === "answered" || answer?.status === "insufficient_data");
  const followUpPrompts = ["Explain that", "What should management do next?", "Compare it with last week"];

  const examples = (status?.tools ?? []).flatMap((tool) => tool.examples).slice(0, 4);

  return (
    <div>
      <PageHeader
        title="Management assistant"
        subtitle="Ask about recorded business performance. Answers use approved reporting tools and your existing permissions."
        actions={
          status ? (
            <StatusPill
              label={status.provider.label}
              tone={status.provider.status === "available" ? "success" : "info"}
            />
          ) : null
        }
      />

      <ErrorBanner message={error} />
      {loading && !status ? <LoadingState label="Preparing the assistant…" /> : null}

      <Panel className="mb-4">
        <form onSubmit={ask} className="space-y-3">
          <label className="block text-xs font-semibold text-[var(--color-text-secondary)]">
            Your question
            <textarea
              className={`${inputClass} mt-1`}
              rows={3}
              maxLength={500}
              value={question}
              onChange={(event) => setQuestion(event.target.value)}
              placeholder="For example: Which ingredients should we buy for the next two weeks?"
            />
          </label>
          <div className="flex flex-wrap items-center gap-2">
            <button type="submit" className={buttonPrimary} disabled={asking || question.trim().length < 3}>
              {asking ? <Loader2 className="h-4 w-4 animate-spin" /> : <Send className="h-4 w-4" />} Ask
            </button>
            <span className="text-[11px] text-[var(--color-text-secondary)]">Advisory only — nothing is changed by asking.</span>
          </div>
        </form>

        {examples.length > 0 && (
          <div className="mt-3 flex flex-wrap gap-2">
            {examples.map((example) => (
              <button
                key={example}
                type="button"
                onClick={() => setQuestion(example)}
                className="rounded-full border border-[var(--color-border)] px-3 py-1 text-xs text-[var(--color-text-secondary)] hover:bg-[var(--color-surface-secondary)]"
              >
                {example}
              </button>
            ))}
          </div>
        )}
      </Panel>

      {answer && (
        <Panel className="mb-4">
          <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
            <h2 className="flex items-center gap-2 text-sm font-bold text-[var(--color-text)]">
              <Bot className="h-4 w-4" /> Answer
            </h2>
            <StatusPill
              label={answer.status.replaceAll("_", " ")}
              tone={answer.status === "answered" ? "success" : answer.status === "denied" ? "danger" : "warning"}
            />
          </div>

          <p className="text-sm text-[var(--color-text)]">{answer.answer}</p>

          {Object.keys(answer.figures).length > 0 && (
            <div className="mt-3 grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
              {Object.entries(answer.figures).map(([key, value]) => (
                <Metric key={key} label={key.replaceAll("_", " ")} value={typeof value === "object" ? JSON.stringify(value) : String(value)} />
              ))}
            </div>
          )}

          <div className="mt-3 grid gap-2 sm:grid-cols-2">
            <Metric label="Tool" value={answer.tool ?? "None"} />
            <Metric label="Period" value={answer.period ? `${answer.period.label} (${answer.period.from} to ${answer.period.to})` : "Not applied"} />
          </div>

          {answer.comparison && (
            <div className="mt-3 rounded-xl border border-[var(--color-border)] p-3">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Comparison</p>
                <StatusPill
                  label={answer.comparison.status.replaceAll("_", " ")}
                  tone={answer.comparison.status === "measured" ? "success" : answer.comparison.status === "denied" ? "danger" : "neutral"}
                />
              </div>
              {answer.comparison.status === "measured" && answer.comparison.current ? (
                <div className="mt-2 grid gap-2 sm:grid-cols-2">
                  <Metric
                    label={`Previous — ${answer.comparison.previous?.period?.label ?? "reported period"}`}
                    value={Object.entries(answer.comparison.previous?.figures ?? {}).map(([key, value]) => `${key.replaceAll("_", " ")}: ${String(value)}`).join(" · ") || "No figures"}
                  />
                  <Metric
                    label={`Compared — ${answer.comparison.current.period?.label ?? "last week"}`}
                    value={Object.entries(answer.comparison.current.figures).map(([key, value]) => `${key.replaceAll("_", " ")}: ${String(value)}`).join(" · ") || "No figures"}
                  />
                </div>
              ) : (
                <p className="mt-1.5 text-[11px] text-[var(--color-text-secondary)]">
                  {answer.comparison.status === "not_requested"
                    ? "This answer reused the previous result; no new comparison was run."
                    : "No comparison figure is shown because none was calculated."}
                </p>
              )}
            </div>
          )}

          {canFollowUp && (
            <div className="mt-3 flex flex-wrap gap-2">
              {followUpPrompts.map((prompt) => (
                <button
                  key={prompt}
                  type="button"
                  disabled={asking}
                  onClick={() => void askQuestion(prompt)}
                  className="rounded-full border border-[var(--color-border)] px-3 py-1 text-xs text-[var(--color-text-secondary)] transition-colors hover:border-[var(--color-accent)] hover:text-[var(--color-accent)] disabled:opacity-40"
                >
                  {prompt}
                </button>
              ))}
            </div>
          )}

          {answer.sources.length > 0 && (
            <div className="mt-3">
              <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Sources</p>
              <ul className="mt-1 list-disc space-y-1 pl-4 text-xs text-[var(--color-text-secondary)]">
                {answer.sources.map((source, index) => (
                  <li key={`${source.type}-${index}`}>{source.type}: {source.description}</li>
                ))}
              </ul>
            </div>
          )}

          {answer.basis.length > 0 && (
            <div className="mt-3">
              <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Basis</p>
              <ul className="mt-1 list-disc space-y-1 pl-4 text-xs text-[var(--color-text-secondary)]">
                {answer.basis.map((line) => <li key={line}>{line}</li>)}
              </ul>
            </div>
          )}

          {answer.limitations.length > 0 && (
            <div className="mt-3">
              <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Limitations</p>
              <ul className="mt-1 list-disc space-y-1 pl-4 text-xs text-[var(--color-text-secondary)]">
                {answer.limitations.map((line) => <li key={line}>{line}</li>)}
              </ul>
            </div>
          )}

          <p className="mt-3 text-[11px] text-[var(--color-text-secondary)]">
            Reference {answer.reference} · {answer.duration_ms} ms · {formatDateTime(answer.created_at)}
            {answer.prompt_injection_flagged ? " · question flagged for unsafe instructions" : ""}
          </p>
        </Panel>
      )}

      <Panel className="mb-4">
        <h2 className="mb-2 flex items-center gap-2 text-sm font-bold text-[var(--color-text)]">
          <ShieldCheck className="h-4 w-4" /> Approved tools
        </h2>
        {!status || status.tools.length === 0 ? (
          <EmptyState message="No reporting tool is available to your role." />
        ) : (
          <ul className="grid gap-2 sm:grid-cols-2">
            {status.tools.map((tool) => (
              <li key={tool.slug} className="rounded-xl border border-[var(--color-border)] px-3 py-2 text-sm">
                <span className="font-medium text-[var(--color-text)]">{tool.label}</span>
                <span className="mt-1 block text-[11px] text-[var(--color-text-secondary)]">{tool.examples.join(" · ")}</span>
              </li>
            ))}
          </ul>
        )}
      </Panel>

      <Panel className="mb-4">
        <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Your recent questions</h2>
        {history.length === 0 ? (
          <EmptyState message="You have not asked the assistant anything yet." />
        ) : (
          <ul className="space-y-2">
            {history.map((row) => (
              <li key={row.reference} className="rounded-xl border border-[var(--color-border)] px-3 py-2">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <span className="text-sm font-medium text-[var(--color-text)]">{row.question}</span>
                  <StatusPill label={row.status.replaceAll("_", " ")} tone={row.status === "answered" ? "success" : "neutral"} />
                </div>
                <p className="mt-1 text-xs text-[var(--color-text-secondary)]">{row.answer}</p>
                <p className="mt-1 text-[11px] text-[var(--color-text-secondary)]">
                  {row.tool ?? "No tool"} · {formatDateTime(row.created_at)}
                </p>
              </li>
            ))}
          </ul>
        )}
      </Panel>

      {status && status.notes.length > 0 && (
        <Panel>
          <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">How the assistant behaves</h2>
          <ul className="list-disc space-y-1 pl-4 text-xs text-[var(--color-text-secondary)]">
            {status.notes.map((line) => <li key={line}>{line}</li>)}
          </ul>
        </Panel>
      )}
    </div>
  );
}
