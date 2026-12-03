import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { Brain, RefreshCw } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { apiMessage } from "@/lib/inventory";
import {
  EmptyState,
  ErrorBanner,
  LoadingState,
  PageHeader,
  Panel,
  StatCard,
  StatusPill,
  buttonSecondary,
} from "@/components/inventory/InventoryUi";
import { FreshnessPanel, Metric, ReliabilityBadge, WarningsPanel } from "@/components/intelligence/IntelligenceUi";
import {
  SEVERITY_TONES,
  formatDay,
  formatMoney,
  formatPercent,
  type DashboardResult,
} from "@/lib/intelligence";

export default function AdminIntelligenceDashboardPage() {
  const { user } = useAuth();
  const [data, setData] = useState<DashboardResult | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await api.get("/admin/intelligence/dashboard");
      setData(response.data.data ?? null);
    } catch (cause) {
      setError(apiMessage(cause, "The intelligence dashboard could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  const sections = data?.sections ?? {};

  return (
    <div>
      <PageHeader
        title="Business intelligence"
        subtitle={`Advisory decision support for ${user?.name ?? "management"}. Every figure is traceable to recorded source data.`}
        actions={
          <button type="button" className={buttonSecondary} onClick={() => void load()} disabled={loading}>
            <RefreshCw className={`h-4 w-4 ${loading ? "animate-spin" : ""}`} /> Refresh
          </button>
        }
      />

      <ErrorBanner message={error} />
      {loading && !data ? <LoadingState label="Assembling intelligence highlights…" /> : null}

      {data && (
        <>
          <WarningsPanel warnings={data.warnings} />
          <FreshnessPanel rows={data.data_freshness} />

          <div className="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            {sections.ingredient_forecast && (
              <StatCard
                label="Ingredient forecast"
                value={sections.ingredient_forecast.at_risk}
                hint={`${sections.ingredient_forecast.ingredients} ingredients analysed · ${sections.ingredient_forecast.forecast_meals} forecast meals`}
                tone={sections.ingredient_forecast.at_risk > 0 ? "warning" : "success"}
              />
            )}
            {sections.production && (
              <StatCard
                label="Production outlook (7 days)"
                value={sections.production.forecast_meals}
                hint={`${sections.production.confirmed_meals} meals already approved`}
                tone="info"
              />
            )}
            {sections.sales && (
              <StatCard
                label="Order value this month"
                value={formatMoney(sections.sales.order_value)}
                hint={`${sections.sales.orders} delivered or completed orders`}
              />
            )}
            {sections.profitability && (
              <StatCard
                label="Estimated gross margin"
                value={formatMoney(sections.profitability.estimated_gross_margin)}
                hint={
                  sections.profitability.estimated_gross_margin === null
                    ? "Recipe costs incomplete"
                    : `${formatPercent(sections.profitability.estimated_gross_margin_percentage)} · estimate, not net profit`
                }
                tone="success"
              />
            )}
            {sections.reservations && (
              <StatCard
                label="Reservation confirmation"
                value={formatPercent(sections.reservations.conversion_percentage)}
                hint={`${sections.reservations.confirmed} confirmed of ${sections.reservations.requests} requests`}
              />
            )}
            {sections.events && (
              <StatCard
                label="Confirmed event guests"
                value={sections.events.confirmed_guests}
                hint={`${sections.events.confirmed_events} events this month`}
                tone="info"
              />
            )}
            {sections.anomalies && (
              <StatCard
                label="Operational indicators"
                value={sections.anomalies.summary.total}
                hint={`${sections.anomalies.summary.high} high · ${sections.anomalies.summary.unacknowledged} awaiting review`}
                tone={sections.anomalies.summary.high > 0 ? "danger" : "neutral"}
              />
            )}
          </div>

          <div className="grid gap-4 lg:grid-cols-2">
            {sections.ingredient_forecast && (
              <Panel>
                <div className="mb-2 flex items-center justify-between gap-2">
                  <h2 className="flex items-center gap-2 text-sm font-bold text-[var(--color-text)]">
                    <Brain className="h-4 w-4" /> Ingredient risk
                  </h2>
                  <ReliabilityBadge reliability={sections.ingredient_forecast.reliability} />
                </div>
                <p className="mb-2 text-xs text-[var(--color-text-secondary)]">{sections.ingredient_forecast.method}</p>
                {sections.ingredient_forecast.top_risks.length === 0 ? (
                  <EmptyState message="No ingredient needs additional purchasing in the next 14 days." />
                ) : (
                  <ul className="space-y-2">
                    {sections.ingredient_forecast.top_risks.map((risk) => (
                      <li key={risk.name} className="flex items-center justify-between gap-2 rounded-xl border border-[var(--color-border)] px-3 py-2 text-sm">
                        <span className="font-medium text-[var(--color-text)]">{risk.name}</span>
                        <span className="text-xs text-[var(--color-text-secondary)]">
                          needs {risk.purchasing_requirement} {risk.base_unit ?? ""} · {risk.available_stock} available
                        </span>
                      </li>
                    ))}
                  </ul>
                )}
                <Link to="/admin/intelligence/ingredient-forecast" className="mt-3 inline-block text-xs font-semibold text-[var(--color-accent)]">
                  Open ingredient forecast →
                </Link>
              </Panel>
            )}

            {sections.production && (
              <Panel>
                <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Production workload outlook</h2>
                <div className="grid gap-2 sm:grid-cols-2">
                  <Metric label="Forecast meals (7 days)" value={sections.production.forecast_meals} />
                  <Metric label="Approved work" value={sections.production.confirmed_meals} />
                  <Metric label="Busiest day" value={sections.production.peak ? `${formatDay(sections.production.peak.date)} · ${sections.production.peak.meals}` : "—"} />
                  <Metric label="Capacity" value={sections.production.capacity === "not_configured" ? "Not configured" : sections.production.capacity} />
                </div>
                <p className="mt-2 text-xs text-[var(--color-text-secondary)]">
                  Workload is advisory. The kitchen command centre remains the operational source of truth.
                </p>
                <Link to="/admin/intelligence/production-forecast" className="mt-3 inline-block text-xs font-semibold text-[var(--color-accent)]">
                  Open production forecast →
                </Link>
              </Panel>
            )}

            {sections.anomalies && (
              <Panel>
                <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Operational indicators for review</h2>
                {sections.anomalies.top.length === 0 ? (
                  <EmptyState message="No anomaly indicator crossed its documented threshold this week." />
                ) : (
                  <ul className="space-y-2">
                    {sections.anomalies.top.map((anomaly) => (
                      <li key={anomaly.key} className="rounded-xl border border-[var(--color-border)] px-3 py-2">
                        <div className="flex items-center justify-between gap-2">
                          <span className="text-sm font-medium text-[var(--color-text)]">{anomaly.label}</span>
                          <StatusPill label={anomaly.severity} tone={SEVERITY_TONES[anomaly.severity]} />
                        </div>
                        <p className="mt-1 text-xs text-[var(--color-text-secondary)]">{anomaly.explanation}</p>
                      </li>
                    ))}
                  </ul>
                )}
                <Link to="/admin/intelligence/anomalies" className="mt-3 inline-block text-xs font-semibold text-[var(--color-accent)]">
                  Review anomalies →
                </Link>
              </Panel>
            )}

            {sections.purchasing && (
              <Panel>
                <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Purchasing recommendations</h2>
                <div className="grid gap-2 sm:grid-cols-2">
                  <Metric label="Suggested items" value={sections.purchasing.suggestions} />
                  <Metric label="Below minimum stock" value={sections.purchasing.below_minimum} />
                </div>
                <p className="mt-2 text-xs text-[var(--color-text-secondary)]">{sections.purchasing.note}</p>
                <Link to="/admin/intelligence/purchasing-suggestions" className="mt-3 inline-block text-xs font-semibold text-[var(--color-accent)]">
                  Open purchasing suggestions →
                </Link>
              </Panel>
            )}
          </div>
        </>
      )}
    </div>
  );
}
