import { useEffect, useRef, useState, type ChangeEvent, type FormEvent } from "react";
import { Link, useNavigate } from "react-router-dom";
import {
  Award,
  Bell,
  Building2,
  Calendar,
  Camera,
  ChevronRight,
  CreditCard,
  FileText,
  GraduationCap,
  LoaderCircle,
  LogOut,
  MapPin,
  MessageSquareHeart,
  ShieldCheck,
  Sparkles,
  Trash2,
  UtensilsCrossed,
  Wallet,
} from "lucide-react";
import customerApi from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";
import { useCustomerAccount } from "@/app/providers/useCustomerAccount";
import { useCustomerDataset } from "@/app/providers/useCustomerDataset";
import CopyButton from "@/components/ui/CopyButton";
import { MotionCard, MotionPage } from "@/components/ui/MotionPrimitives";
import AccountSecurityPanel from "@/components/account/AccountSecurityPanel";
import TwoFactorSecurityPanel from "@/components/account/TwoFactorSecurityPanel";
import PasskeySecurityPanel from "@/components/account/PasskeySecurityPanel";
import ChangePasswordPanel from "@/components/account/ChangePasswordPanel";
import PhoneTakenDialog from "@/components/account/PhoneTakenDialog";
import CustomerCreditPanel from "@/components/account/CustomerCreditPanel";
import CustomerAvatar from "@/components/customer/CustomerAvatar";
import {
  notifyCustomerProfileUpdated,
  storeCustomer,
  type CustomerProfileRecord,
} from "@/lib/customerProfile";
import { profileSaveFailure } from "@/lib/profileErrors";
import { formatCedis, getOrderStatusMeta } from "@/lib/hospitality";

type CustomerProfile = CustomerProfileRecord;

/** Shape returned by `GET /customer/orders` (see CustomerController::orderRow). */
type CustomerOrderRecord = {
  id: number;
  order_number: string;
  order_type: string;
  status: string;
  payment_status: string;
  total: string | number;
  created_at: string;
  items: Array<{ item_name: string; quantity: number }>;
};

type PortalAccess = { corporate: boolean; school: boolean };

const NO_PORTALS: PortalAccess = { corporate: false, school: false };


export default function CustomerAccountPage() {
  const navigate = useNavigate();
  const fileInput = useRef<HTMLInputElement>(null);
  const account = useCustomerAccount();
  const profileState = useCustomerDataset<CustomerProfile>("profile");
  const ordersState = useCustomerDataset<CustomerOrderRecord[]>("orders");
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
  const [saveError, setSaveError] = useState("");
  const [phoneTaken, setPhoneTaken] = useState(false);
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
    setSaveError("");
    try {
      const res = await customerApi.patch<{ data: CustomerProfile }>("/customer/profile", { name, email: email.trim() || null, phone });
      account.setDataset("profile", res.data.data);
      storeCustomer(res.data.data);
      notifyCustomerProfileUpdated();
      // Show what was stored, which may be normalised from what was typed.
      setName(res.data.data.name);
      setEmail(res.data.data.email ?? "");
      setPhone(res.data.data.phone);
      setNotice("Account profile updated.");
    } catch (cause) {
      const failure = profileSaveFailure(cause, "Your profile was not saved. Check your connection and try again.");
      if (failure.phoneTaken) setPhoneTaken(true);
      else setSaveError(failure.message);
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
    { to: "/account/security", label: "Login & Security", icon: ShieldCheck },
    { to: "/account/feedback", label: "Feedback", icon: MessageSquareHeart },
    { to: "/account/marketing", label: "Preferences", icon: Sparkles },
    ...(portals.corporate ? [{ to: "/account/corporate", label: "Corporate Meals", icon: Building2 }] : []),
    ...(portals.school ? [{ to: "/account/schools", label: "School Portal", icon: GraduationCap }] : []),
  ];

  return (
    <div>
      <PageHeader
        eyebrow={profile?.reference ? `Guest portal · ${profile.reference}` : "Guest portal"}
        title={`Welcome, ${profile?.name || "Guest"}`}
        subtitle={`${profile?.loyalty_points ?? 0} loyalty points · Manage your profile, addresses, security and the orders linked to this account.`}
        align="start"
        actions={
          <>
            <Link to="/delivery" className="sd-btn sd-btn--primary sd-btn--sm">Order delivery</Link>
            <Link to="/account/notifications" className="sd-btn sd-btn--secondary sd-btn--sm">
              <Bell size={15} aria-hidden="true" /> Notifications
            </Link>
            <button type="button" onClick={() => void logout()} className="sd-btn sd-btn--ghost sd-btn--sm">
              <LogOut size={15} aria-hidden="true" /> Sign out
            </button>
            <CustomerAvatar src={profile?.profile_photo_url} name={profile?.name} size="sm" />
          </>
        }
      />

      <MotionPage className="sd-container grid gap-8 py-8 sm:py-10">
        {notice && <p role="status" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-success)_12%,transparent)] p-3 text-sm text-[var(--color-success)]">{notice}</p>}
        {profileState.status === "loading" && !profile && (
          <p role="status" className="sd-panel flex items-center gap-2 text-sm text-[var(--color-text-secondary)]">
            <LoaderCircle size={16} className="animate-spin" aria-hidden="true" /> Loading your account…
          </p>
        )}
        {profileState.error && <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-3 text-sm text-[var(--color-danger)]">Your account details could not be refreshed.</p>}

        <nav aria-label="Account sections">
          <h2 className="sd-eyebrow mb-3">Account sections</h2>
          <div className="grid grid-cols-2 gap-2.5 sm:grid-cols-3 lg:grid-cols-4">
            {quickLinks.map(({ to, label, icon: Icon }) => (
              <MotionCard key={to}>
                <Link
                  to={to}
                  className="sd-card group flex min-h-[84px] flex-col justify-between gap-2 p-4 text-sm font-semibold text-[var(--color-text)] no-underline transition-colors hover:border-[var(--color-accent)] h-full"
                >
                  <Icon size={17} className="text-[var(--color-accent)]" aria-hidden="true" />
                  <span className="flex items-center justify-between gap-2">
                    {label}
                    <ChevronRight size={14} className="text-[var(--color-text-secondary)] transition-transform group-hover:translate-x-0.5" aria-hidden="true" />
                  </span>
                </Link>
              </MotionCard>
            ))}
          </div>
        </nav>

        <div className="grid gap-6 lg:grid-cols-2">
          <section className="sd-panel">
            <h2 className="sd-headline-md">Profile details</h2>
            <form onSubmit={saveProfile} className="mt-4 grid gap-4">
              <label className="sd-field">
                <span className="sd-field-label">Name</span>
                <input value={name} onChange={(e) => setName(e.target.value)} className="sd-input" />
              </label>
              <label className="sd-field">
                <span className="sd-field-label">Email</span>
                <input type="email" value={email} onChange={(e) => setEmail(e.target.value)} className="sd-input" />
              </label>
              <label className="sd-field">
                <span className="sd-field-label">Phone</span>
                <input value={phone} onChange={(e) => setPhone(e.target.value)} className="sd-input" />
              </label>
              {saveError && <p role="alert" className="sd-error">{saveError}</p>}
              <button type="submit" disabled={saving} className="sd-btn sd-btn--primary sm:justify-self-start">
                {saving ? "Saving…" : "Save profile"}
              </button>
            </form>
          </section>

          <section className="sd-panel" aria-labelledby="profile-image-heading">
            <div className="flex items-center gap-2">
              <Camera size={17} className="text-[var(--color-accent)]" aria-hidden="true" />
              <h2 id="profile-image-heading" className="sd-headline-md">Profile image</h2>
            </div>
            <p className="sd-body mt-1 text-[var(--color-text-secondary)]">This image appears beside your account and sign-out controls.</p>
            <div className="mt-4 flex flex-wrap items-center gap-4">
              <CustomerAvatar src={avatarPreview || profile?.profile_photo_url} name={profile?.name} size="lg" />
              <div className="flex flex-wrap items-center gap-2">
                <input
                  ref={fileInput}
                  type="file"
                  accept="image/jpeg,image/png,image/webp"
                  onChange={chooseAvatar}
                  className="sr-only"
                  id="avatar-file"
                />
                <label htmlFor="avatar-file" className="sd-btn sd-btn--ghost sd-btn--sm cursor-pointer">
                  <Camera size={15} aria-hidden="true" /> Choose image
                </label>
                {avatarFile && (
                  <button type="button" onClick={() => void uploadAvatar()} disabled={avatarBusy} className="sd-btn sd-btn--primary sd-btn--sm">
                    {avatarBusy ? <LoaderCircle size={15} className="animate-spin" aria-hidden="true" /> : null}
                    {avatarBusy ? "Uploading…" : "Upload image"}
                  </button>
                )}
                {!avatarFile && profile?.profile_photo_url && (
                  <button type="button" onClick={() => void removeAvatar()} disabled={avatarBusy} className="sd-btn sd-btn--ghost sd-btn--sm text-[var(--color-danger)]">
                    <Trash2 size={15} aria-hidden="true" /> Remove
                  </button>
                )}
              </div>
            </div>
            <p className="mt-3 text-xs text-[var(--color-text-secondary)]">JPG, PNG or WebP · 5 MB maximum · at least 64 × 64 pixels.</p>
            {avatarNotice && <p role="status" className="mt-3 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-success)_12%,transparent)] p-3 text-sm text-[var(--color-success)]">{avatarNotice}</p>}
            {avatarError && <p role="alert" className="mt-3 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-3 text-sm text-[var(--color-danger)]">{avatarError}</p>}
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
          <TwoFactorSecurityPanel accountType="customer" />
          <div className="lg:col-span-2">
            <PasskeySecurityPanel accountType="customer" />
          </div>
        </div>

        <div>
          <h2 className="sd-eyebrow mb-3">Credit</h2>
          <CustomerCreditPanel />
        </div>

        <section aria-labelledby="recent-orders-heading">
          <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
            <h2 id="recent-orders-heading" className="sd-eyebrow">Your orders</h2>
            <Link to="/track-order" className="text-sm font-semibold text-[var(--color-accent)]">Track an order →</Link>
          </div>
          {orders.length === 0 ? (
            <p className="sd-panel text-sm text-[var(--color-text-secondary)]">No orders have been linked to this account. Guest orders are not linked automatically.</p>
          ) : (
            <div className="grid gap-3">
              {orders.map((order) => {
                const statusMeta = getOrderStatusMeta(order.status);
                return (
                  <article key={order.id} className="sd-card p-4 sm:p-5">
                    <div className="flex flex-wrap items-start justify-between gap-2">
                      <div className="min-w-0">
                        <h3 className="sd-headline-sm flex flex-wrap items-center gap-2">
                          <span className="font-mono tabular-nums">{order.order_number}</span>
                          <span className="sd-chip px-2 py-0.5 text-[11px] capitalize">{order.order_type.replace("_", " ")}</span>
                        </h3>
                        <p className="mt-1 text-sm text-[var(--color-text-secondary)]">{new Date(order.created_at).toLocaleString()}</p>
                      </div>
                      <div className="flex flex-col items-end gap-1.5">
                        <p className="font-display text-lg font-bold tabular-nums">{formatCedis(order.total)}</p>
                        <span className="sd-chip px-2 py-0.5 text-[11px]">{statusMeta.label}</span>
                      </div>
                    </div>
                    <p className="mt-2 text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">Payment {order.payment_status}</p>
                    <p className="mt-2 text-sm text-[var(--color-text-secondary)]">{order.items.map((item) => `${item.quantity} × ${item.item_name}`).join(", ")}</p>
                    <div className="mt-3 flex flex-wrap gap-2">
                      <CopyButton value={order.order_number} label="Copy" />
                      <Link to={`/track-order?order=${encodeURIComponent(order.order_number)}`} className="sd-btn sd-btn--ghost sd-btn--sm">
                        Track order
                      </Link>
                    </div>
                  </article>
                );
              })}
            </div>
          )}
        </section>
      </MotionPage>
      {phoneTaken && <PhoneTakenDialog onClose={() => setPhoneTaken(false)} />}
    </div>
  );
}
