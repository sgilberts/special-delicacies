import { useEffect, useRef, useState, type ChangeEvent, type FormEvent } from "react";
import { Link, useNavigate } from "react-router-dom";
import {
  Award,
  Bell,
  Building2,
  Calendar,
  Camera,
  CreditCard,
  FileText,
  GraduationCap,
  LoaderCircle,
  LogOut,
  MapPin,
  MessageSquareHeart,
  Sparkles,
  Trash2,
  UtensilsCrossed,
  Wallet,
} from "lucide-react";
import customerApi from "@/lib/customerApi";
import { useCustomerAccount } from "@/app/providers/useCustomerAccount";
import { useCustomerDataset } from "@/app/providers/useCustomerDataset";
import CopyButton from "@/components/ui/CopyButton";
import AccountSecurityPanel from "@/components/account/AccountSecurityPanel";
import ChangePasswordPanel from "@/components/account/ChangePasswordPanel";
import CustomerCreditPanel from "@/components/account/CustomerCreditPanel";
import CustomerAvatar from "@/components/customer/CustomerAvatar";
import {
  notifyCustomerProfileUpdated,
  storeCustomer,
  type CustomerProfileRecord,
} from "@/lib/customerProfile";
import { formatCedis, getOrderStatusMeta, getSpiceTileAccent } from "@/lib/hospitality";
import type { OrderRecord } from "@/types/api";

type CustomerProfile = CustomerProfileRecord;

type PortalAccess = { corporate: boolean; school: boolean };

const NO_PORTALS: PortalAccess = { corporate: false, school: false };

export default function CustomerAccountPage() {
  const navigate = useNavigate();
  const fileInput = useRef<HTMLInputElement>(null);
  const account = useCustomerAccount();
  const profileState = useCustomerDataset<CustomerProfile>("profile");
  const ordersState = useCustomerDataset<OrderRecord[]>("orders");
  const portalsState = useCustomerDataset<PortalAccess>("portals");
  const profile = profileState.data ?? null;
  const orders = ordersState.data ?? [];
  const portals = portalsState.data ?? NO_PORTALS;
  const seededProfileId = useRef<number | null>(null);
  const [name, setName] = useState("");
  const [email, setEmail] = useState("");
  const [phone, setPhone] = useState("");
  const [saving, setSaving] = useState(false);
  const [notice, setNotice] = useState("");
  const [avatarFile, setAvatarFile] = useState<File | null>(null);
  const [avatarPreview, setAvatarPreview] = useState<string | null>(null);
  const [avatarBusy, setAvatarBusy] = useState(false);
  const [avatarError, setAvatarError] = useState("");
  const [avatarNotice, setAvatarNotice] = useState("");

  // The profile arrives from the account cache; seed the editable fields once
  // per customer so a background refresh never overwrites what is being typed.
  useEffect(() => {
    if (!profile || seededProfileId.current === profile.id) return;
    seededProfileId.current = profile.id;
    setName(profile.name || "");
    setEmail(profile.email || "");
    setPhone(profile.phone || "");
  }, [profile]);

  useEffect(() => {
    return () => {
      if (avatarPreview) URL.revokeObjectURL(avatarPreview);
    };
  }, [avatarPreview]);

  const saveProfile = async (e: FormEvent) => {
    e.preventDefault();
    setSaving(true);
    setNotice("");
    try {
      const res = await customerApi.patch<{ data: CustomerProfile }>("/customer/profile", { name, email, phone });
      account.setDataset("profile", res.data.data);
      storeCustomer(res.data.data);
      notifyCustomerProfileUpdated();
      setNotice("Account profile updated.");
    } finally {
      setSaving(false);
    }
  };

  const chooseAvatar = (event: ChangeEvent<HTMLInputElement>) => {
    const file = event.target.files?.[0];
    setAvatarError("");
    setAvatarNotice("");
    if (!file) return;
    if (!["image/jpeg", "image/png", "image/webp"].includes(file.type)) {
      setAvatarError("Choose a JPG, PNG or WebP image.");
      return;
    }
    if (file.size > 5 * 1024 * 1024) {
      setAvatarError("The image must be 5 MB or smaller.");
      return;
    }
    if (avatarPreview) URL.revokeObjectURL(avatarPreview);
    setAvatarFile(file);
    setAvatarPreview(URL.createObjectURL(file));
  };

  const uploadAvatar = async () => {
    if (!avatarFile) return;
    setAvatarBusy(true);
    setAvatarError("");
    setAvatarNotice("");
    try {
      const form = new FormData();
      form.append("avatar", avatarFile);
      const response = await customerApi.post<{ data: CustomerProfile; message?: string }>("/customer/profile/avatar", form);
      account.setDataset("profile", response.data.data);
      storeCustomer(response.data.data);
      notifyCustomerProfileUpdated();
      setAvatarFile(null);
      if (avatarPreview) URL.revokeObjectURL(avatarPreview);
      setAvatarPreview(null);
      if (fileInput.current) fileInput.current.value = "";
      setAvatarNotice(response.data.message || "Profile image updated.");
    } catch (cause) {
      const data = (cause as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } })?.response?.data;
      setAvatarError(data?.errors?.avatar?.[0] || data?.message || "The image could not be uploaded.");
    } finally {
      setAvatarBusy(false);
    }
  };

  const removeAvatar = async () => {
    setAvatarBusy(true);
    setAvatarError("");
    setAvatarNotice("");
    try {
      const response = await customerApi.delete<{ data: CustomerProfile; message?: string }>("/customer/profile/avatar");
      account.setDataset("profile", response.data.data);
      storeCustomer(response.data.data);
      notifyCustomerProfileUpdated();
      setAvatarNotice(response.data.message || "Profile image removed.");
    } catch {
      setAvatarError("The profile image could not be removed.");
    } finally {
      setAvatarBusy(false);
    }
  };

  const logout = async () => {
    try {
      await customerApi.post("/customer/logout");
    } catch {
      // ignore
    }
    // Drop this customer's cached records and realtime subscription before the
    // next sign-in can mount any account page.
    account.signOut();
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
    ...(portals.corporate ? [{ to: "/account/corporate", label: "Corporate Meals", icon: Building2 }] : []),
    ...(portals.school ? [{ to: "/account/schools", label: "School Portal", icon: GraduationCap }] : []),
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
          <div className="flex items-center gap-4">
            <CustomerAvatar src={profile?.profile_photo_url} name={profile?.name} size="lg" />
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
          </div>
          <div className="flex flex-wrap items-center gap-2.5">
            <Link to="/delivery" className="btn-accent !px-5">
              Order Delivery
            </Link>
            <button type="button" onClick={logout} className="btn-ghost">
              <LogOut className="h-4 w-4" />
              Sign out
            </button>
            <CustomerAvatar
              src={profile?.profile_photo_url}
              name={profile?.name}
              size="sm"
              className="ml-1"
            />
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

        <section className="pub-card p-6" aria-labelledby="profile-image-heading">
          <div className="flex items-center gap-2">
            <Camera className="h-5 w-5 text-[var(--color-accent)]" />
            <h2 id="profile-image-heading" className="font-display text-lg font-extrabold text-[var(--color-text)]">
              Profile image
            </h2>
          </div>
          <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
            This image appears beside your account and sign-out controls.
          </p>
          <div className="mt-4 flex flex-wrap items-center gap-4">
            <CustomerAvatar
              src={avatarPreview || profile?.profile_photo_url}
              name={profile?.name}
              size="lg"
            />
            <div className="flex flex-wrap items-center gap-2">
              <input
                ref={fileInput}
                type="file"
                accept="image/jpeg,image/png,image/webp"
                onChange={chooseAvatar}
                className="sr-only"
                id="avatar-file"
              />
              <label htmlFor="avatar-file" className="btn-ghost cursor-pointer">
                <Camera className="h-4 w-4" /> Choose image
              </label>
              {avatarFile && (
                <button type="button" onClick={() => void uploadAvatar()} disabled={avatarBusy} className="btn-accent">
                  {avatarBusy ? <LoaderCircle className="h-4 w-4 animate-spin" /> : null}
                  {avatarBusy ? "Uploading…" : "Upload image"}
                </button>
              )}
              {!avatarFile && profile?.profile_photo_url && (
                <button
                  type="button"
                  onClick={() => void removeAvatar()}
                  disabled={avatarBusy}
                  className="btn-ghost !text-rose-500 !border-rose-500/40"
                >
                  <Trash2 className="h-4 w-4" /> Remove
                </button>
              )}
            </div>
          </div>
          <p className="mt-3 text-xs text-[var(--color-text-secondary)]">JPG, PNG or WebP · 5 MB maximum · at least 64 × 64 pixels.</p>
          {avatarNotice && (
            <p role="status" className="mt-3 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-sm font-medium text-emerald-700 dark:text-emerald-300">
              {avatarNotice}
            </p>
          )}
          {avatarError && (
            <p role="alert" className="mt-3 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm font-medium text-rose-700 dark:text-rose-300">
              {avatarError}
            </p>
          )}
        </section>
      </div>

      <div className="grid gap-6 lg:grid-cols-2">
        <ChangePasswordPanel />
        <AccountSecurityPanel
          accountType="customer"
          email={profile?.email}
          phone={profile?.phone}
          emailVerifiedAt={profile?.email_verified_at}
          phoneVerifiedAt={profile?.phone_verified_at}
          onVerified={() => { void profileState.refresh(); }}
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
                  </div>
                  <div className="flex flex-wrap items-center gap-2.5">
                    <span className="tabular-nums font-extrabold text-[var(--color-text)]">
                      {formatCedis(order.total_amount)}
                    </span>
                    <CopyButton value={order.order_number} label="Copy" />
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
