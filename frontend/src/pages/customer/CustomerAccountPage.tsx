import { useEffect, useState, type FormEvent } from "react";
import { Link, useNavigate } from "react-router-dom";
import {
  Award,
  Bell,
  Building2,
  Calendar,
  CreditCard,
  FileText,
  GraduationCap,
  LogOut,
  MapPin,
  MessageSquareHeart,
  Sparkles,
  UtensilsCrossed,
  Wallet,
} from "lucide-react";
import CopyReference from "@/components/ui/CopyReference";
import customerApi from "@/lib/customerApi";
import AccountSecurityPanel from "@/components/account/AccountSecurityPanel";
import CustomerCreditPanel from "@/components/account/CustomerCreditPanel";
import { formatCedis, getOrderStatusMeta, getSpiceTileAccent } from "@/lib/hospitality";
import type { OrderRecord } from "@/types/api";

type CustomerProfile = {
  id: number;
  reference?: string;
  name: string;
  email: string | null;
  phone: string;
  email_verified_at?: string | null;
  phone_verified_at?: string | null;
  loyalty_points?: number;
};

export default function CustomerAccountPage() {
  const navigate = useNavigate();
  const [profile, setProfile] = useState<CustomerProfile | null>(null);
  const [orders, setOrders] = useState<OrderRecord[]>([]);
  const [name, setName] = useState("");
  const [email, setEmail] = useState("");
  const [phone, setPhone] = useState("");
  const [saving, setSaving] = useState(false);
  const [notice, setNotice] = useState("");

  useEffect(() => {
    Promise.all([
      customerApi.get<{ data: CustomerProfile }>("/customer/profile"),
      customerApi.get<{ data: OrderRecord[] }>("/customer/orders"),
    ])
      .then(([pRes, oRes]) => {
        const p = pRes.data.data;
        setProfile(p);
        setName(p.name || "");
        setEmail(p.email || "");
        setPhone(p.phone || "");
        setOrders(oRes.data.data || []);
      })
      .catch(() => {
        // Fallback handled gracefully
      });
  }, []);

  const saveProfile = async (e: FormEvent) => {
    e.preventDefault();
    setSaving(true);
    setNotice("");
    try {
      const res = await customerApi.patch<{ data: CustomerProfile }>("/customer/profile", { name, email, phone });
      setProfile(res.data.data);
      setNotice("Account profile updated.");
    } finally {
      setSaving(false);
    }
  };

  const logout = async () => {
    try {
      await customerApi.post("/customer/logout");
    } catch {
      // ignore
    }
    localStorage.removeItem("special_delicacies_customer_token");
    localStorage.removeItem("special_delicacies_customer");
    sessionStorage.removeItem("special_delicacies_customer_token");
    sessionStorage.removeItem("special_delicacies_customer");
    navigate("/account/login", { replace: true });
  };

  const quickLinks = [
    { to: "/account/reservations", label: "Reservations", icon: Calendar },
    { to: "/account/addresses", label: "Saved Addresses", icon: MapPin },
    { to: "/account/deposits", label: "Deposits & Advances", icon: Wallet },
    { to: "/account/loyalty", label: "Loyalty Points", icon: Award },
    { to: "/account/catering", label: "Catering Requests", icon: UtensilsCrossed },
    { to: "/account/documents", label: "Invoices & Quotes", icon: FileText },
    { to: "/account/payments", label: "Payment History", icon: CreditCard },
    { to: "/account/notifications", label: "Notifications", icon: Bell },
    { to: "/account/feedback", label: "Feedback", icon: MessageSquareHeart },
    { to: "/account/marketing", label: "Preferences", icon: Sparkles },
    { to: "/account/corporate", label: "Corporate Meals", icon: Building2 },
    { to: "/account/schools", label: "School Portal", icon: GraduationCap },
  ];

  return (
    <div className="mx-auto max-w-6xl space-y-7 px-4 py-8 md:py-10">
      {/* Guest Welcome Hero Card */}
      <div className="relative overflow-hidden rounded-3xl border border-[var(--color-border)] bg-[var(--color-surface)] p-6 sm:p-8 shadow-[var(--shadow-sm)]">
        <div
          className="absolute inset-x-0 top-0 h-1.5"
          style={{ background: "var(--gradient-sunset-spice)" }}
          aria-hidden="true"
        />
        <div className="flex flex-wrap items-center justify-between gap-4">
          <div>
            <p className="text-xs font-bold uppercase tracking-[0.2em] text-[var(--color-accent)]">
              Guest Portal {profile?.reference ? `· ${profile.reference}` : ""}
            </p>
            <h1 className="font-display mt-1.5 text-2xl sm:text-3xl font-extrabold text-[var(--color-text)]">
              Welcome, {profile?.name || "Guest"}
            </h1>
            <div className="mt-2 inline-flex items-center gap-2 rounded-full bg-[var(--accent-bg)] px-3.5 py-1 text-xs font-bold text-[var(--color-accent)]">
              <Award size={14} />
              <span className="tabular-nums">{profile?.loyalty_points ?? 0} Loyalty Points</span>
            </div>
          </div>
          <div className="flex flex-wrap gap-2.5">
            <Link to="/delivery" className="btn-accent !px-5">
              Order Delivery
            </Link>
            <button type="button" onClick={logout} className="btn-ghost">
              <LogOut className="h-4 w-4" />
              Sign out
            </button>
          </div>
        </div>
      </div>

      {/* Colorful Quick-Link Module Tiles */}
      <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
        {quickLinks.map((item, idx) => {
          const tile = getSpiceTileAccent(idx);
          return (
            <Link
              key={item.to}
              to={item.to}
              className="pub-card pub-card-hover flex items-center gap-3 p-4 no-underline"
            >
              <span className={`grid h-10 w-10 shrink-0 place-items-center rounded-xl border ${tile.bg} ${tile.text} ${tile.border}`}>
                <item.icon className="h-5 w-5" />
              </span>
              <span className="text-xs sm:text-sm font-bold leading-snug text-[var(--color-text)]">{item.label}</span>
            </Link>
          );
        })}
      </div>

      <div className="grid gap-6 lg:grid-cols-2">
        <section className="pub-card p-6">
          <h2 className="font-display text-lg font-extrabold text-[var(--color-text)]">Profile details</h2>
          {notice && (
            <p className="mt-3 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-sm font-medium text-emerald-700 dark:text-emerald-300">
              {notice}
            </p>
          )}
          <form onSubmit={saveProfile} className="mt-4 space-y-4">
            <div>
              <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Name</label>
              <input value={name} onChange={(e) => setName(e.target.value)} className="pub-input" />
            </div>
            <div>
              <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Email</label>
              <input type="email" value={email} onChange={(e) => setEmail(e.target.value)} className="pub-input" />
            </div>
            <div>
              <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Phone</label>
              <input value={phone} onChange={(e) => setPhone(e.target.value)} className="pub-input" />
            </div>
            <button type="submit" disabled={saving} className="btn-accent">
              {saving ? "Saving..." : "Save Profile"}
            </button>
          </form>
        </section>

        <AccountSecurityPanel
          accountType="customer"
          email={profile?.email}
          phone={profile?.phone}
          emailVerifiedAt={profile?.email_verified_at}
          phoneVerifiedAt={profile?.phone_verified_at}
        />
      </div>

      <CustomerCreditPanel />

      <section className="pub-card p-6">
        <div className="flex items-center justify-between gap-2 pb-4 border-b border-[var(--color-border)]">
          <h2 className="font-display text-lg font-extrabold text-[var(--color-text)]">Recent Orders</h2>
          <Link to="/track-order" className="text-sm font-bold no-underline text-[var(--color-accent)] hover:underline">
            Track order →
          </Link>
        </div>
        {orders.length === 0 ? (
          <p className="mt-4 text-sm text-[var(--color-text-secondary)]">You have not placed any orders yet.</p>
        ) : (
          <div className="mt-4 space-y-3">
            {orders.map((order) => {
              const statusMeta = getOrderStatusMeta(order.status);
              return (
                <div
                  key={order.id}
                  className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-[var(--color-border)] bg-[var(--color-background)] p-4"
                >
                  <div>
                    <div className="flex items-center gap-2.5">
                      <p className="font-display font-bold tabular-nums text-[var(--color-text)]">{order.order_number}</p>
                      <span className={`inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[10px] font-bold uppercase ${statusMeta.badgeClass}`}>
                        <span className="h-1.5 w-1.5 rounded-full" style={{ background: statusMeta.dotColor }} />
                        {statusMeta.label}
                      </span>
                    </div>
                    <p className="mt-0.5 text-xs capitalize text-[var(--color-text-secondary)]">
                      {order.order_type.replace("_", " ")} · {new Date(order.created_at).toLocaleDateString()}
                    </p>
                    <div className="mt-2">
                      <CopyReference value={order.order_number} label="Copy reference" />
                    </div>
                  </div>
                  <div className="flex items-center gap-3">
                    <span className="tabular-nums font-extrabold text-[var(--color-text)]">
                      {formatCedis(order.total ?? order.total_amount)}
                    </span>
                    <Link
                      to={`/track-order?order=${encodeURIComponent(order.order_number)}`}
                      className="btn-ghost !min-h-9 !px-3.5 !text-xs no-underline"
                    >
                      Track
                    </Link>
                  </div>
                </div>
              );
            })}
          </div>
        )}
      </section>
    </div>
  );
}
