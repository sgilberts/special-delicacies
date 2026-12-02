import { useEffect, useState, type FormEvent } from "react";
import { useNavigate } from "react-router-dom";
import { Link } from "react-router-dom";
import {
  ArrowUpRight,
  Bell,
  CalendarCheck,
  ChevronRight,
  FileText,
  Heart,
  LogOut,
  MapPin,
  Receipt,
  ShieldCheck,
  ShoppingBag,
  Sparkles,
  UtensilsCrossed,
  Wallet,
} from "lucide-react";
import customerApi from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";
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
  { to: "/account/notifications", label: "Notifications", icon: Bell },
  { to: "/account/loyalty", label: "My loyalty", icon: Sparkles },
  { to: "/account/feedback", label: "My feedback", icon: Heart },
  { to: "/account/marketing", label: "Marketing preferences", icon: ShieldCheck },
  { to: "/account/addresses", label: "Addresses", icon: MapPin },
  { to: "/account/deposits", label: "Deposits & advances", icon: Wallet },
  { to: "/account/documents", label: "Quotations & invoices", icon: FileText },
  { to: "/account/payments", label: "Payments & receipts", icon: Receipt },
  { to: "/account/catering", label: "Catering", icon: UtensilsCrossed },
  { to: "/account/corporate", label: "Corporate meals", icon: ShoppingBag },
  { to: "/account/schools", label: "School meals", icon: CalendarCheck },
  { to: "/account/organisations", label: "Organisations", icon: ArrowUpRight },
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
    <div>
      <PageHeader
        eyebrow="My account"
        title="Your account"
        subtitle="Manage your profile and view orders placed while signed in."
        align="start"
        actions={
          <>
            <Link to="/account/notifications" className="sd-btn sd-btn--secondary sd-btn--sm">
              <Bell size={15} aria-hidden="true" /> Notifications
            </Link>
            <button type="button" onClick={() => void logout()} className="sd-btn sd-btn--ghost sd-btn--sm">
              <LogOut size={15} aria-hidden="true" /> Sign out
            </button>
            {profile && <span className="self-center font-mono text-xs text-[var(--color-text-secondary)]">Customer ID: {profile.id}</span>}
          </>
        }
      />

      <div className="sd-container grid gap-8 py-8 sm:py-10">
        {message && <p role="status" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-success)_12%,transparent)] p-3 text-sm text-[var(--color-success)]">{message}</p>}
        {error && <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-3 text-sm text-[var(--color-danger)]">{error}</p>}

        {profile && (
          <form onSubmit={update} className="sd-panel grid gap-4 sm:grid-cols-3">
            <div className="sm:col-span-3">
              <h2 className="sd-eyebrow">Profile details</h2>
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

        <nav aria-label="Account sections">
          <h2 className="sd-eyebrow mb-3">Account sections</h2>
          <div className="grid grid-cols-2 gap-2.5 sm:grid-cols-3 lg:grid-cols-4">
            {ACCOUNT_LINKS.map(({ to, label, icon: Icon }) => (
              <Link
                key={to}
                to={to}
                className="sd-card group flex min-h-[84px] flex-col justify-between gap-2 p-4 text-sm font-semibold text-[var(--color-text)] no-underline transition-colors hover:border-[var(--color-accent)]"
              >
                <Icon size={17} className="text-[var(--color-accent)]" aria-hidden="true" />
                <span className="flex items-center justify-between gap-2">
                  {label}
                  <ChevronRight size={14} className="text-[var(--color-text-secondary)] transition-transform group-hover:translate-x-0.5" aria-hidden="true" />
                </span>
              </Link>
            ))}
          </div>
        </nav>

        {profile && (
          <div>
            <h2 className="sd-eyebrow mb-3">Security & verification</h2>
            <AccountSecurityPanel accountType="customer" email={profile.email} phone={profile.phone} emailVerifiedAt={profile.email_verified_at} phoneVerifiedAt={profile.phone_verified_at} onVerified={() => void refreshProfile()} />
          </div>
        )}

        <div>
          <h2 className="sd-eyebrow mb-3">Credit</h2>
          <CustomerCreditPanel />
        </div>

        <section>
          <h2 className="sd-eyebrow mb-3">Your orders</h2>
          {orders.length === 0 ? (
            <p className="sd-panel text-sm text-[var(--color-text-secondary)]">No orders have been linked to this account. Guest orders are not linked automatically.</p>
          ) : (
            <div className="grid gap-3">
              {orders.map(order => (
                <article key={order.order_number} className="sd-card p-4 sm:p-5">
                  <div className="flex flex-wrap items-start justify-between gap-2">
                    <div className="min-w-0">
                      <h3 className="sd-headline-sm flex flex-wrap items-center gap-2">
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
        </section>
      </div>
    </div>
  );
}
