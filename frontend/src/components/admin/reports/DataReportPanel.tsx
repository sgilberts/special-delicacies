import { useCallback, useEffect, useMemo, useState } from "react";
import api from "@/lib/api";
import ReportControls from "@/components/admin/reports/ReportControls";
import SummaryCards from "@/components/admin/reports/SummaryCards";
import DataTable from "@/components/admin/reports/DataTable";
import type { ReportConfig } from "@/components/admin/reports/reportConfigs";
import {
  asRecord,
  formatReportDate,
  reportExportPath,
  reportQueryParams,
  type PeriodMeta,
  type ReportKey,
  type ReportPagination,
  type ReportPreset,
} from "@/lib/reports";
import { serverSortParams, type PageSizeOption, type SortState } from "@/lib/tableModel";

type ReportResponse = {
  period: PeriodMeta;
  /** Sent by reports that withhold figures from viewers without a financial grant. */
  financial_visible?: boolean;
  summary: Record<string, unknown>;
  rows: Record<string, unknown>[];
  pagination: ReportPagination;
  definitions?: Record<string, string>;
};

type Props = {
  report: ReportKey;
  config: ReportConfig;
  preset: ReportPreset;
  from: string;
  to: string;
  onPreset: (value: ReportPreset) => void;
  onFrom: (value: string) => void;
  onTo: (value: string) => void;
  canExport: boolean;
};

/** Reports open at the same ten rows per page as every other table. */
const DEFAULT_PER_PAGE = 10;

/** One report tab: filters, summary cards, paginated rows and a scoped CSV export. */
export default function DataReportPanel({ report, config, preset, from, to, onPreset, onFrom, onTo, canExport }: Props) {
  const [data, setData] = useState<ReportResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [exporting, setExporting] = useState(false);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState<PageSizeOption>(DEFAULT_PER_PAGE);
  const [sorting, setSorting] = useState<{ report: ReportKey; sort: SortState }>({ report, sort: null });
  // The panel stays mounted between tabs, and a sort key belongs to one report.
  const sort = sorting.report === report ? sorting.sort : null;
  const [search, setSearch] = useState("");
  const [debouncedSearch, setDebouncedSearch] = useState("");
  const [filters, setFilters] = useState<Record<string, string>>({});

  useEffect(() => {
    const timer = setTimeout(() => setDebouncedSearch(search), 300);

    return () => clearTimeout(timer);
  }, [search]);

  const filterKey = JSON.stringify(filters);
  const query = useMemo(
    () => ({ ...reportQueryParams({ preset, from, to, search: debouncedSearch, page, perPage, filters }), ...serverSortParams(sort) }),
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [preset, from, to, debouncedSearch, page, perPage, filterKey, sort],
  );

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await api.get<{ data: ReportResponse }>(config.endpoint, { params: query });
      setData(response.data.data);
    } catch {
      setError(config.errorMessage);
      setData(null);
    } finally {
      setLoading(false);
    }
  }, [config.endpoint, config.errorMessage, query]);

  useEffect(() => {
    void load();
  }, [load]);

  // A new period or filter always restarts at the first page.
  useEffect(() => {
    setPage(1);
  }, [preset, from, to, debouncedSearch, filterKey]);

  const exportCsv = async () => {
    setExporting(true);
    setError("");
    try {
      const response = await api.get(reportExportPath(report, { preset, from, to, search: debouncedSearch, filters }), {
        responseType: "blob",
      });
      const url = URL.createObjectURL(response.data as Blob);
      const anchor = document.createElement("a");
      anchor.href = url;
      anchor.download = `${report}-${data?.period.from ?? "report"}-to-${data?.period.to ?? "report"}.csv`;
      anchor.click();
      URL.revokeObjectURL(url);
    } catch {
      setError("The CSV export could not be created.");
    } finally {
      setExporting(false);
    }
  };

  const columns = config.columns.map((column) => (
    column.financial && data?.financial_visible === false ? { ...column, sortType: undefined } : column
  ));

  const cards = data ? config.summary(asRecord(data.summary)) : [];

  return (
    <div className="space-y-4">
      <header>
        <h2 className="text-lg font-black tracking-tight text-[var(--color-text)]">{config.title}</h2>
        <p className="mt-1 text-sm text-[var(--color-text-secondary)]">{config.description}</p>
      </header>

      <ReportControls
        preset={preset}
        from={from}
        to={to}
        onPreset={onPreset}
        onFrom={onFrom}
        onTo={onTo}
        search={search}
        onSearch={setSearch}
        searchPlaceholder={config.searchPlaceholder}
        onExport={() => void exportCsv()}
        exporting={exporting}
        canExport={canExport}
        periodLabel={data ? `${data.period.label} · compared with ${data.period.previous.label}` : undefined}
      >
        {config.filters?.map((filter) => (
          <label key={filter.key} className="text-xs font-semibold text-[var(--color-text-secondary)]">
            {filter.label}
            <select
              aria-label={filter.label}
              value={filters[filter.key] ?? ""}
              onChange={(event) => setFilters((current) => ({ ...current, [filter.key]: event.target.value }))}
              className="ml-2 min-h-10 rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 text-sm text-[var(--color-text)]"
            >
              <option value="">All</option>
              {filter.options.map((option) => (
                <option key={option.value} value={option.value}>
                  {option.label}
                </option>
              ))}
            </select>
          </label>
        ))}
      </ReportControls>

      <SummaryCards cards={cards} loading={loading} />

      <DataTable
        columns={columns}
        rows={data?.rows ?? []}
        loading={loading}
        error={error}
        emptyLabel={config.emptyLabel}
        pagination={data?.pagination}
        onPage={setPage}
        onPageSizeChange={(size) => {
          setPerPage(size);
          setPage(1);
        }}
        sort={sort}
        onSort={(next) => {
          setSorting({ report, sort: next });
          setPage(1);
        }}
        caption={`${report.replace(/-/g, " ")} report rows`}
      />

      {data?.definitions && (
        <section className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4 text-xs text-[var(--color-text-secondary)]">
          <h3 className="mb-2 text-xs font-bold uppercase tracking-wide text-[var(--color-text)]">How these figures are defined</h3>
          <ul className="space-y-1">
            {Object.entries(data.definitions).map(([key, definition]) => (
              <li key={key}>
                <span className="font-semibold text-[var(--color-text)]">{key.replace(/_/g, " ")}</span> — {definition}
              </li>
            ))}
          </ul>
          <p className="mt-2">
            Figures come from the existing records only. Amounts are grouped by currency and never converted or combined.
            {" "}
            Last updated {formatReportDate(new Date().toISOString())}.
          </p>
        </section>
      )}
    </div>
  );
}
