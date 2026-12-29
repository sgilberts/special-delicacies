import { useCallback, useEffect, useState } from "react";
import { Loader2, RefreshCw } from "lucide-react";
import api from "@/lib/api";
import { apiMessage } from "@/lib/inventory";
import {
  EmptyState,
  ErrorBanner,
  LoadingState,
  Modal,
  PageHeader,
  Panel,
  StatCard,
  buttonPrimary,
  buttonSecondary,
  inputClass,
} from "@/components/inventory/InventoryUi";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import { DEFAULT_PAGE_SIZE } from "@/lib/tableModel";
import { Metric, SeverityPill } from "@/components/intelligence/IntelligenceUi";
import { formatDateTime, type AnomalyResult } from "@/lib/intelligence";

type ThresholdRule = AnomalyResult["rules"][number];

// Phase 27 — evidence-based operational anomaly indicators. Acknowledging an
// indicator records that management has seen it; it does not fix anything.

export default function AdminAnomaliesPage() {
  const [data, setData] = useState<AnomalyResult | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [ackKey, setAckKey] = useState<string | null>(null);
  const [note, setNote] = useState("");
  const [saving, setSaving] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await api.get("/admin/intelligence/anomalies");
      setData(response.data.data ?? null);
    } catch (cause) {
      setError(apiMessage(cause, "Operational indicators could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  const submitAcknowledgement = async () => {
    if (!ackKey) return;
    setSaving(true);
    setError("");
    try {
      await api.post(`/admin/intelligence/anomalies/${encodeURIComponent(ackKey)}/acknowledge`, { note: note || null });
      setAckKey(null);
      setNote("");
      await load();
    } catch (cause) {
      setError(apiMessage(cause, "The indicator could not be acknowledged."));
    } finally {
      setSaving(false);
    }
  };

  // The rules arrive in one response, so the shared table sorts and pages them.
  const ruleColumns: DataTableColumn<ThresholdRule>[] = [
    {
      key: "rule",
      label: "Rule",
      cardTitle: true,
      sortValue: (rule) => rule.key,
      sortType: "text",
      render: (rule) => <span className="font-medium">{rule.key.replaceAll("_", " ")}</span>,
    },
    {
      key: "description",
      label: "Description",
      hideBelow: "md",
      sortValue: (rule) => rule.description,
      sortType: "text",
      render: (rule) => <span className="text-[var(--color-text-secondary)]">{rule.description}</span>,
    },
  ];

  return (
    <div>
      <PageHeader
        title="Operational anomalies"
        subtitle="Indicators that crossed a documented threshold, with the evidence and a suggested investigation."
        actions={
          <button type="button" className={buttonSecondary} onClick={() => void load()} disabled={loading}>
            {loading ? <Loader2 className="h-4 w-4 animate-spin" /> : <RefreshCw className="h-4 w-4" />} Refresh
          </button>
        }
      />

      <ErrorBanner message={error} />
      {loading && !data ? <LoadingState label="Checking operational thresholds…" /> : null}

      {data && (
        <>
          <div className="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard label="Indicators" value={data.summary.total} hint={`${data.window.from} to ${data.window.to}`} />
            <StatCard label="High severity" value={data.summary.high} tone={data.summary.high > 0 ? "danger" : "success"} />
            <StatCard label="Medium severity" value={data.summary.medium} tone="warning" />
            <StatCard label="Awaiting review" value={data.summary.unacknowledged} tone="info" />
          </div>

          <Panel className="mb-4">
            <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Detected indicators</h2>
            {data.anomalies.length === 0 ? (
              <EmptyState message="No indicator crossed its documented threshold in this window." />
            ) : (
              <div className="space-y-3">
                {data.anomalies.map((anomaly) => (
                  <div key={anomaly.key} className="rounded-xl border border-[var(--color-border)] p-3">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                      <div className="flex flex-wrap items-center gap-2">
                        <SeverityPill severity={anomaly.severity} />
                        <span className="text-sm font-semibold text-[var(--color-text)]">{anomaly.label}</span>
                        <span className="text-[11px] uppercase tracking-wider text-[var(--color-text-secondary)]">{anomaly.module}</span>
                      </div>
                      <span className="text-xs text-[var(--color-text-secondary)]">{formatDateTime(anomaly.occurred_at)}</span>
                    </div>

                    <div className="mt-2 grid gap-2 sm:grid-cols-3">
                      <Metric label="Observed" value={`${anomaly.observed} ${anomaly.unit}`} />
                      <Metric label="Baseline" value={`${anomaly.baseline} ${anomaly.unit}`} />
                      <Metric label="Rule" value={anomaly.rule} />
                    </div>

                    <p className="mt-2 text-xs text-[var(--color-text-secondary)]">{anomaly.explanation}</p>
                    <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Investigate: {anomaly.investigation}</p>

                    {anomaly.source_references.length > 0 && (
                      <p className="mt-1 text-[11px] text-[var(--color-text-secondary)]">
                        Evidence: {anomaly.source_references
                          .map((source) => [source.type, source.reference ?? source.item ?? source.supplier, source.id ? `#${source.id}` : null].filter(Boolean).join(" "))
                          .join(" · ")}
                      </p>
                    )}

                    <div className="mt-2 flex flex-wrap items-center gap-2">
                      {anomaly.acknowledgement ? (
                        <span className="text-[11px] text-[var(--color-text-secondary)]">
                          Acknowledged {formatDateTime(anomaly.acknowledgement.acknowledged_at)}
                          {anomaly.acknowledgement.note ? ` · ${anomaly.acknowledgement.note}` : ""}
                        </span>
                      ) : (
                        <button type="button" className={buttonPrimary} onClick={() => { setAckKey(anomaly.key); setNote(""); }}>
                          Acknowledge
                        </button>
                      )}
                    </div>
                  </div>
                ))}
              </div>
            )}
          </Panel>

          <Panel className="mb-4">
            <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Threshold rules in use</h2>
            <DataTable
              columns={ruleColumns}
              rows={data.rules}
              rowKey={(rule) => rule.key}
              caption="Threshold rules in use"
              emptyLabel="No threshold rule is documented."
              defaultPageSize={DEFAULT_PAGE_SIZE}
            />
          </Panel>

          <Panel>
            <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Limitations</h2>
            <ul className="list-disc space-y-1 pl-4 text-xs text-[var(--color-text-secondary)]">
              {data.limitations.map((line) => (
                <li key={line}>{line}</li>
              ))}
            </ul>
          </Panel>
        </>
      )}

      {ackKey && (
        <Modal
          title="Acknowledge indicator"
          onClose={() => setAckKey(null)}
          footer={
            <>
              <button type="button" className={buttonSecondary} onClick={() => setAckKey(null)} disabled={saving}>Cancel</button>
              <button type="button" className={buttonPrimary} onClick={() => void submitAcknowledgement()} disabled={saving}>
                {saving ? <Loader2 className="h-4 w-4 animate-spin" /> : null} Acknowledge
              </button>
            </>
          }
        >
          <label className="block text-xs font-semibold text-[var(--color-text-secondary)]">
            Note (optional)
            <textarea
              className={`${inputClass} mt-1`}
              rows={3}
              maxLength={500}
              value={note}
              onChange={(event) => setNote(event.target.value)}
              placeholder="What has been checked or what happens next"
            />
          </label>
          <p className="mt-2 text-xs text-[var(--color-text-secondary)]">
            Acknowledging records that management has reviewed this indicator. It does not change any operational record.
          </p>
        </Modal>
      )}
    </div>
  );
}
