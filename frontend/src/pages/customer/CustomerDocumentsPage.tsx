import { useState } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, FileText, Receipt } from "lucide-react";
import customerApi from "@/lib/customerApi";
import { useCustomerAccount } from "@/app/providers/useCustomerAccount";
import { useCustomerDataset } from "@/app/providers/useCustomerDataset";
import { useCustomerFinancialRealtime, useCustomerId } from "@/hooks/useCustomerFinancialRealtime";
import PageHeader from "@/components/public/PageHeader";
import { MotionCard, MotionPage } from "@/components/ui/MotionPrimitives";

type Doc = {
  id: number;
  document_number: string;
  document_type: "quotation" | "invoice";
  status: string;
  issue_date: string | null;
  expiry_date: string | null;
  total: string;
  currency: string;
  organisation: { name: string } | null;
};

export default function CustomerDocumentsPage() {
  const account = useCustomerAccount();
  const [type, setType] = useState<"quotation" | "invoice">("quotation");
  // Both document lists are preloaded at sign-in, so switching tabs is instant.
  const quotations = useCustomerDataset<Doc[]>("quotations");
  const invoices = useCustomerDataset<Doc[]>("invoices");
  const active = type === "quotation" ? quotations : invoices;
  const documents = active.data ?? [];
  const restricted = active.restricted;
  const error = active.error;
  const loading = active.status === "loading" && active.data === undefined;

  // A committed payment patches the affected row only; the list keeps its
  // order, the selected tab and the customer's scroll position.
  const customerId = useCustomerId();
  useCustomerFinancialRealtime(customerId, {
    onDocument: (event) => {
      const resource = event.kind === "quotation" ? "quotations" : "invoices";
      const current = (resource === "quotations" ? quotations.data : invoices.data) ?? [];
      customerApi.get<{ data: Doc }>(`/customer/${resource}/${event.document_id}`)
        .then((response) => {
          account.setDataset(resource, current.map((doc) => (doc.id === event.document_id ? { ...doc, ...response.data.data } : doc)));
        })
        .catch(() => undefined);
    },
  });

  return (
    <div>
      <PageHeader
        eyebrow="Your account"
        title="Quotations and invoices"
        subtitle="Issued documents for your customer account and eligible organisation memberships."
        align="start"
        actions={
          <Link to="/account" className="sd-btn sd-btn--ghost sd-btn--sm">
            <ArrowLeft size={15} aria-hidden="true" /> Back to account
          </Link>
        }
      />

      <MotionPage className="sd-container grid gap-4 py-8 sm:py-10">
        <div className="sd-tabs" role="tablist" aria-label="Commercial documents">
          {(["quotation", "invoice"] as const).map((value) => {
            const Icon = value === "quotation" ? FileText : Receipt;
            return (
              <button
                key={value}
                type="button"
                role="tab"
                aria-selected={type === value}
                onClick={() => setType(value)}
                className="sd-tab"
              >
                <Icon size={15} aria-hidden="true" /> {value === "quotation" ? "Quotations" : "Invoices"}
              </button>
            );
          })}
        </div>

        {restricted && (
          <p role="status" className="sd-inset p-4 text-sm text-[var(--color-text-secondary)]">
            Verify both your email address and telephone number to view quotations and invoices.{" "}
            <Link to="/account" className="font-semibold text-[var(--color-accent)]">Go to verification</Link>.
          </p>
        )}

        {error && (
          <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">
            <span>{error}</span>
            <button type="button" onClick={() => void active.refresh()} className="sd-btn sd-btn--ghost sd-btn--sm">Retry</button>
          </div>
        )}

        {loading ? (
          <p className="text-sm text-[var(--color-text-secondary)]">Loading documents…</p>
        ) : restricted || error ? null : documents.length === 0 ? (
          <p className="sd-panel text-sm text-[var(--color-text-secondary)]">
            No issued {type === "quotation" ? "quotations" : "invoices"} are available.
          </p>
        ) : (
          <div className="grid gap-3">
            {documents.map((document) => (
              <MotionCard key={document.id}>
                <Link
                  to={`/account/documents/${document.document_type}/${document.id}`}
                  className="sd-card grid gap-2 p-4 text-[var(--color-text)] no-underline transition-colors hover:border-[var(--color-accent)] sm:grid-cols-[1fr_auto] sm:items-center"
                >
                  <div>
                    <h2 className="sd-headline-sm font-mono">{document.document_number}</h2>
                    <p className="sd-body text-[var(--color-text-secondary)]">
                      {document.organisation?.name ? `${document.organisation.name} · ` : ""}
                      {document.issue_date ? `Issued ${document.issue_date}` : ""}
                      {document.expiry_date ? ` · Expires ${document.expiry_date}` : ""}
                    </p>
                  </div>
                  <div className="flex items-center justify-between gap-4 sm:justify-end">
                    <span className="sd-chip capitalize">{document.status}</span>
                    <span className="sd-label-lg font-bold tabular-nums">{document.currency} {document.total}</span>
                  </div>
                </Link>
              </MotionCard>
            ))}
          </div>
        )}
      </MotionPage>
    </div>
  );
}
