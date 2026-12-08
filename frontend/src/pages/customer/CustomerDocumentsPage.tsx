import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, FileText, Receipt } from "lucide-react";
import customerApi from "@/lib/customerApi";
import { useCustomerFinancialRealtime, useCustomerId } from "@/hooks/useCustomerFinancialRealtime";
import PageHeader from "@/components/public/PageHeader";

type Doc = { id: number; document_number: string; document_type: "quotation" | "invoice"; status: string; issue_date: string | null; expiry_date: string | null; total: string; currency: string; organisation: { name: string } | null };

export default function CustomerDocumentsPage() {
  const [type, setType] = useState<"quotation" | "invoice">("quotation");
  const [documents, setDocuments] = useState<Doc[]>([]);
  const [error, setError] = useState("");

  useEffect(() => {
    setError("");
    customerApi.get<{ data: Doc[] }>(`/customer/${type === "quotation" ? "quotations" : "invoices"}`)
      .then(response => setDocuments(response.data.data))
      .catch(() => setError("We could not load your documents. Please sign in again."));
  }, [type]);

  // A committed payment patches the affected row only; the list keeps its
  // order, the selected tab and the customer's scroll position.
  const customerId = useCustomerId();
  useCustomerFinancialRealtime(customerId, {
    onDocument: (event) => {
      const resource = event.kind === "quotation" ? "quotations" : "invoices";
      customerApi.get<{ data: Doc }>(`/customer/${resource}/${event.document_id}`)
        .then(response => setDocuments(current => current.map(doc => (doc.id === event.document_id ? { ...doc, ...response.data.data } : doc))))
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

      <div className="sd-container py-8 sm:py-10">
        <div className="sd-tabs mb-5" role="tablist" aria-label="Commercial documents">
          {(["quotation", "invoice"] as const).map(value => (
            <button
              key={value}
              role="tab"
              aria-selected={type === value}
              onClick={() => setType(value)}
              className="sd-tab"
            >
              {value === "quotation" ? <FileText size={15} aria-hidden="true" /> : <Receipt size={15} aria-hidden="true" />}
              {value === "quotation" ? "Quotations" : "Invoices"}
            </button>
          ))}
        </div>

        {error && <p role="alert" className="mb-4 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">{error}</p>}

        {documents.length === 0 ? (
          <p className="sd-panel text-sm text-[var(--color-text-secondary)]">
            No issued {type === "quotation" ? "quotations" : "invoices"} are available.
          </p>
        ) : (
          <div className="grid gap-3">
            {documents.map(document => (
              <Link
                key={document.id}
                to={`/account/documents/${document.document_type}/${document.id}`}
                className="sd-card grid gap-3 p-4 text-[var(--color-text)] no-underline transition-colors hover:border-[var(--color-accent)] sm:grid-cols-[1fr_auto] sm:items-center sm:p-5"
              >
                <div className="min-w-0">
                  <h2 className="sd-headline-sm truncate">{document.document_number}</h2>
                  <p className="sd-body mt-1 text-[var(--color-text-secondary)]">
                    {document.organisation?.name ? `${document.organisation.name} · ` : ""}
                    {document.issue_date ? `Issued ${document.issue_date}` : ""}
                    {document.expiry_date ? ` · Expires ${document.expiry_date}` : ""}
                  </p>
                </div>
                <div className="flex items-center justify-between gap-4 sm:justify-end">
                  <span className="sd-chip capitalize">{document.status}</span>
                  <span className="sd-label-lg font-bold">{document.currency} {document.total}</span>
                </div>
              </Link>
            ))}
          </div>
        )}
      </div>
    </div>
  );
}
