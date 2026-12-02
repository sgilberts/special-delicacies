import { useEffect, useState, type FormEvent } from "react";
import { useNavigate } from "react-router-dom";
import { Link } from "react-router-dom";
import { ArrowUpRight, Bell, LogOut } from "lucide-react";
import customerApi from "@/lib/customerApi";
import AccountSecurityPanel from "@/components/account/AccountSecurityPanel";
import CustomerCreditPanel from "@/components/account/CustomerCreditPanel";

type Profile = { id: number; name: string; phone: string; email: string | null; is_active: boolean; email_verified_at: string | null; phone_verified_at: string | null };
type CustomerOrder = { order_number: string; order_type: string; status: string; payment_status: string; total: string; created_at: string; organisation?: { id: number; name: string } | null; items: { item_name: string; quantity: number }[]; production_progress?: { milestone: string | null; fulfilment_method: string; fulfilment_date: string | null }[] };

// Phase 17: coarse operational milestones only — no kitchen notes or staff detail.
const progressLabels: Record<string, string> = {
  production_queued: "Queued for the kitchen",
  order_accepted: "Order accepted",
  preparation_started: "Preparation started",
  preparation_completed: "Preparation completed",
  being_packaged: "Being packaged",
  ready_for_collection: "Ready for collection",
  ready_for_dispatch: "Ready for dispatch",
  fulfilled: "Fulfilled",
  cancelled: "Cancelled",
  in_progress: "In progress",
};

const ACCOUNT_LINKS = [
  { to: "/account/notifications", label: "Notifications" },
  { to: "/account/loyalty", label: "My loyalty" },
  { to: "/account/feedback", label: "My feedback" },
  { to: "/account/marketing", label: "Marketing preferences" },
  { to: "/account/addresses", label: "Addresses" },
  { to: "/account/deposits", label: "Deposits & advances" },
  { to: "/account/documents", label: "Quotations & invoices" },
  { to: "/account/payments", label: "Payments & receipts" },
  { to: "/account/catering", label: "Catering" },
  { to: "/account/corporate", label: "Corporate meals" },
  { to: "/account/schools", label: "School meals" },
  { to: "/account/organisations", label: "Organisations" },
];

function statusClass(status: string): string {
  const key = status.replaceAll("_", "-");
  const known = ["pending", "confirmed", "preparing", "ready", "out-for-delivery", "delivered", "completed", "cancelled"];
  return known.includes(key) ? `sd-status sd-status--${key}` : "sd-status";
}

export default function CustomerAccountPage() {
  const navigate = useNavigate();
  const [profile, setProfile] = useState<Profile | null>(null);
  const [orders, setOrders] = useState<CustomerOrder[]>([]);
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");

  useEffect(() => {
    Promise.all([customerApi.get<{ data: Profile }>("/customer/profile"), customerApi.get<{ data: CustomerOrder[] }>("/customer/orders")])
      .then(([p, o]) => { setProfile(p.data.data); setOrders(o.data.data); })
      .catch(() => setError("We could not load your account. Please sign in again."));
  }, []);

  async function update(event: FormEvent) {
    event.preventDefault(); if (!profile) return;
    setMessage(""); setError("");
    try {
      const response = await customerApi.patch<{ data: Profile }>("/customer/profile", { name: profile.name, phone: profile.phone, email: profile.email || null });
      setProfile(response.data.data); setMessage("Profile updated.");
    } catch { setError("Profile update failed. Check that your telephone number is not already used by another account."); }
  }

  async function logout() {
    try { await customerApi.post("/customer/logout"); } catch { /* The local session still needs clearing. */ }
    sessionStorage.removeItem("special_delicacies_customer_token");
    navigate("/account/login", { replace: true });
  }

  async function refreshProfile() {
    const response = await customerApi.get<{ data: Profile }>("/customer/profile");
    setProfile(response.data.data);
  }

  return (
    <div className="mx-auto w-full max-w-6xl px-4 py-8 sm:px-6 sm:py-10">
      <header className="mb-6 flex flex-wrap items-end justify-between gap-3">
        <div>
          <span className="sd-eyebrow mb-1">My account</span>
          <h1 className="sd-headline-lg">Your account</h1>
          <p className="sd-body mt-1 text-[var(--color-text-secondary)]">
            Manage your profile and view orders placed while signed in.
            {profile && <span className="ml-2 text-xs opacity-80">Customer ID: {profile.id}</span>}
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
          <Link to="/account/notifications" className="sd-btn sd-btn--secondary sd-btn--sm">
            <Bell size={15} aria-hidden="true" />
            Notifications
          </Link>
          <button type="button" onClick={() => void logout()} className="sd-btn sd-btn--ghost sd-btn--sm">
            <LogOut size={15} aria-hidden="true" />
            Sign out
          </button>
        </div>
      </header>

      {message && <p role="status" className="mb-4 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-success)_12%,transparent)] p-3 text-sm text-[var(--color-success)]">{message}</p>}
      {error && <p role="alert" className="mb-4 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-3 text-sm text-[var(--color-danger)]">{error}</p>}

      {profile && (
        <form onSubmit={update} className="sd-card mb-6 grid gap-4 p-5 sm:grid-cols-3 sm:p-6">
          <div className="sm:col-span-3">
            <h2 className="sd-headline-sm">Profile details</h2>
          </div>
          <label className="sd-field">
            <span className="sd-field-label">Name</span>
            <input required value={profile.name} onChange={e => setProfile({ ...profile, name: e.target.value })} className="sd-input" />
          </label>
          <label className="sd-field">
            <span className="sd-field-label">Telephone</span>
            <input required type="tel" value={profile.phone} onChange={e => setProfile({ ...profile, phone: e.target.value })} className="sd-input" />
          </label>
          <label className="sd-field">
            <span className="sd-field-label">Email (optional)</span>
            <input type="email" value={profile.email ?? ""} onChange={e => setProfile({ ...profile, email: e.target.value || null })} className="sd-input" />
          </label>
          <button className="sd-btn sd-btn--primary sm:col-span-3 sm:justify-self-start">Save profile</button>
        </form>
      )}

      <nav aria-label="Account sections" className="mb-6 grid grid-cols-2 gap-2.5 sm:grid-cols-3 lg:grid-cols-4">
        {ACCOUNT_LINKS.map(({ to, label }) => (
          <Link
            key={to}
            to={to}
            className="sd-card flex min-h-[72px] flex-col justify-between gap-2 p-3.5 text-sm font-semibold text-[var(--color-text)] no-underline transition-colors hover:border-[var(--color-accent)]"
          >
            <ArrowUpRight size={16} className="text-[var(--color-accent)]" aria-hidden="true" />
            <span>{label}</span>
          </Link>
        ))}
      </nav>

      {profile && <div className="mb-6"><AccountSecurityPanel accountType="customer" email={profile.email} phone={profile.phone} emailVerifiedAt={profile.email_verified_at} phoneVerifiedAt={profile.phone_verified_at} onVerified={() => void refreshProfile()} /></div>}
      <div className="mb-8"><CustomerCreditPanel /></div>

      <h2 className="sd-headline-md mb-3">Your orders</h2>
      {orders.length === 0 ? (
        <p className="sd-card p-5 text-sm text-[var(--color-text-secondary)]">No orders have been linked to this account. Guest orders are not linked automatically.</p>
      ) : (
        <div className="space-y-3">
          {orders.map(order => (
            <article key={order.order_number} className="sd-card p-4 sm:p-5">
              <div className="flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0">
                  <h3 className="flex flex-wrap items-center gap-2 font-display text-base font-bold">
                    {order.order_number}
                    <span className="sd-chip px-2 py-0.5 text-[11px]">{order.organisation?.name ?? "Personal"}</span>
                  </h3>
                  <p className="mt-1 text-sm text-[var(--color-text-secondary)]">{new Date(order.created_at).toLocaleString()}</p>
                </div>
                <div className="flex flex-col items-end gap-1.5">
                  <p className="font-display text-lg font-bold">GH₵{Number(order.total).toFixed(2)}</p>
                  <span className={statusClass(order.status)}>{order.status.replaceAll("_", " ")}</span>
                </div>
              </div>
              <p className="mt-2 text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">Payment {order.payment_status}</p>
              <p className="mt-2 text-sm text-[var(--color-text-secondary)]">{order.items.map(item => `${item.quantity} × ${item.item_name}`).join(", ")}</p>
              {order.production_progress && order.production_progress.length > 0 && (
                <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
                  Kitchen progress: {order.production_progress.map(progress => progressLabels[progress.milestone ?? "in_progress"] ?? "In progress").join(" · ")}
                </p>
              )}
            </article>
          ))}
        </div>
      )}
    </div>
  );
}
