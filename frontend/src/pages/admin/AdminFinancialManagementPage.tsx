import { Link } from "react-router-dom";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { PageHeader, Panel, PolicyBanner } from "@/components/finance/FinanceUi";
import { ArrowRight, BookOpen, Coins, CreditCard, Landmark, Layers, PieChart, Receipt, Wallet } from "lucide-react";

interface Area {
  label: string;
  to: string;
  description: string;
  icon: React.ElementType;
  permissions: string[];
}

const AREAS: Area[] = [
  {
    label: "Income & Expense Categories",
    to: "/admin/financials/categories",
    description: "Owner-defined classifications with change history. No historical receipt is reclassified.",
    icon: Layers,
    permissions: ["financials.categories.view"],
  },
  {
    label: "Accounts Receivable",
    to: "/admin/financials/receivables",
    description: "Outstanding issued invoices, partial payments, applied credit and ageing.",
    icon: Receipt,
    permissions: ["financials.receivables.view"],
  },
  {
    label: "Accounts Payable",
    to: "/admin/financials/payables",
    description: "Recorded supplier invoices and supplier totals. No settlement is recorded.",
    icon: Wallet,
    permissions: ["financials.payables.view"],
  },
  {
    label: "Customer Credit Limits",
    to: "/admin/financials/credit-limits",
    description: "Approved exposure ceilings with independent approval. Prepaid credit stays separate.",
    icon: CreditCard,
    permissions: ["financials.credit_limits.view", "financials.credit_limits.set"],
  },
  {
    label: "Cost Centres",
    to: "/admin/financials/cost-centres",
    description: "The configurable cost-centre structure. Attribution awaits an approved rule.",
    icon: Landmark,
    permissions: ["financials.cost_centres.view"],
  },
  {
    label: "Operational Summary",
    to: "/admin/financials/operational-summary",
    description: "Operational measures with definitions, tax totals and refund tracking. Not a statutory P&L.",
    icon: PieChart,
    permissions: ["financials.operational_summary.view"],
  },
];

const EXISTING_LINKS = [
  { label: "Financial dashboard", to: "/admin/financials", permissions: ["financials.view"] },
  { label: "Payment allocations", to: "/admin/payment-allocations", permissions: ["financials.allocations.view", "financials.allocations.manage"] },
  { label: "Deposits & credit", to: "/admin/customer-credit", permissions: ["financials.deposits.view", "financials.customer_credit.view"] },
  { label: "Refunds", to: "/admin/refunds", permissions: ["financials.refunds.view", "financials.refunds.initiate", "financials.refunds.approve"] },
  { label: "Credit notes", to: "/admin/credit-notes", permissions: ["financials.credit_notes.view", "financials.credit_notes.create", "financials.credit_notes.approve"] },
];

export default function AdminFinancialManagementPage() {
  const { user } = useAuth();
  const permissions = user?.permissions ?? [];
  const visibleAreas = AREAS.filter((area) => hasAnyPermission(permissions, area.permissions, user?.roles));

  return (
    <div className="space-y-5">
      <PageHeader
        title="Financial Management"
        subtitle="Phase 25 extends the existing financial records with classification, receivables, payables, credit controls and operational reporting."
      />

      <PolicyBanner
        tone="info"
        title="This area extends the existing financial architecture — it does not replace it"
        lines={[
          "Payment transactions, allocations, deposits, customer credit, refunds and credit notes remain the canonical records.",
          "Every figure shown is read from those records. Nothing on these screens recalculates an invoice balance or invents a rate.",
          "Sections the application cannot yet support are listed with the decision that blocks them rather than estimated.",
        ]}
      />

      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
        {visibleAreas.map((area) => {
          const Icon = area.icon;
          return (
            <Link
              key={area.to}
              to={area.to}
              className="group rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4 shadow-sm transition-colors hover:border-[var(--color-accent)]"
            >
              <div className="flex items-start justify-between gap-3">
                <span className="rounded-xl bg-[var(--color-surface-secondary)] p-2 text-[var(--color-accent)]">
                  <Icon className="h-5 w-5" aria-hidden="true" />
                </span>
                <ArrowRight className="h-4 w-4 text-[var(--color-text-secondary)] transition-transform group-hover:translate-x-0.5" aria-hidden="true" />
              </div>
              <p className="mt-3 text-sm font-semibold text-[var(--color-text)]">{area.label}</p>
              <p className="mt-1 text-xs leading-relaxed text-[var(--color-text-secondary)]">{area.description}</p>
            </Link>
          );
        })}
      </div>

      <Panel>
        <div className="flex items-center gap-2">
          <Coins className="h-4 w-4 text-[var(--color-accent)]" aria-hidden="true" />
          <h2 className="text-sm font-semibold text-[var(--color-text)]">Existing financial workspaces</h2>
        </div>
        <div className="mt-3 flex flex-wrap gap-2">
          {EXISTING_LINKS.filter((link) => hasAnyPermission(permissions, link.permissions, user?.roles)).map((link) => (
            <Link
              key={link.to}
              to={link.to}
              className="rounded-xl border border-[var(--color-border)] px-3 py-1.5 text-xs font-semibold text-[var(--color-text-secondary)] hover:bg-[var(--color-surface-secondary)]"
            >
              {link.label}
            </Link>
          ))}
        </div>
      </Panel>

      <Panel>
        <div className="flex items-center gap-2">
          <BookOpen className="h-4 w-4 text-[var(--color-accent)]" aria-hidden="true" />
          <h2 className="text-sm font-semibold text-[var(--color-text)]">What Phase 25 does not do</h2>
        </div>
        <ul className="mt-2 grid gap-1 text-xs text-[var(--color-text-secondary)] sm:grid-cols-2">
          <li>No second ledger, payment table, invoice balance or refund path.</li>
          <li>No supplier payment or settlement record.</li>
          <li>No bank statement import or cash-count workflow.</li>
          <li>No tax rate administration or statutory tax claim.</li>
          <li>No profit or loss figure: the cost side does not exist yet.</li>
          <li>No credit-limit enforcement until the owner approves the policy.</li>
        </ul>
      </Panel>
    </div>
  );
}
