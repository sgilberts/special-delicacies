import { useEffect, useState } from "react";
import { NavLink, Link, useLocation } from "react-router-dom";
import { Menu, ShoppingBag, Utensils } from "lucide-react";
import ThemeToggle from "./ThemeToggle";
import NotificationBell from "./NotificationBell";
import OrderBagButton from "./OrderBagButton";
import { useOrderBag } from "@/lib/orderBag";
import { publicNavLinks } from "./publicNavLinks";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import { useRestaurantName } from "@/hooks/useRestaurantName";
import { assetUrl } from "@/lib/assetUrl";
import Tooltip from "@/components/ui/Tooltip";
import CustomerAvatar from "@/components/customer/CustomerAvatar";
import customerApi from "@/lib/customerApi";
import {
  customerToken,
  readStoredCustomer,
  storeCustomer,
  type CustomerProfileRecord,
} from "@/lib/customerProfile";

interface PublicHeaderProps {
  /** Opens the shared mobile navigation drawer (owned by PublicLayout). */
  onOpenNav: () => void;
  /** Opens the signed-in order bag pane (owned by PublicLayout). */
  onOpenBag: () => void;
}

export default function PublicHeader({ onOpenNav, onOpenBag }: PublicHeaderProps) {
  // Subscribing to the route re-renders the header on navigation, so signing
  // in or out reveals the signed-in bag control without a reload.
  useLocation();
  const { content } = useRestaurantContent();
  const logoUrl = assetUrl(content.restaurant_logo);
  const restaurantName = useRestaurantName();
  const [customer, setCustomer] = useState<CustomerProfileRecord | null>(() => readStoredCustomer());
  const signedIn = Boolean(customerToken());
  const { lines: bagLines } = useOrderBag();
  const bagCount = bagLines.reduce((total, line) => total + line.quantity, 0);

  // Keep the Account control's avatar in step with the uploaded profile image.
  useEffect(() => {
    const sync = () => setCustomer(readStoredCustomer());
    window.addEventListener("sd:customer-profile-updated", sync);
    window.addEventListener("storage", sync);
    if (customerToken()) {
      customerApi
        .get<{ data: CustomerProfileRecord }>("/customer/profile")
        .then((response) => {
          setCustomer(response.data.data);
          storeCustomer(response.data.data);
        })
        .catch(() => {
          // The stored cache remains the fallback when the session has expired.
        });
    }
    return () => {
      window.removeEventListener("sd:customer-profile-updated", sync);
      window.removeEventListener("storage", sync);
    };
  }, []);

  const navLinkClass = ({ isActive }: { isActive: boolean }) =>
    `relative text-sm font-semibold transition-all px-2.5 2xl:px-3 py-2 rounded-full whitespace-nowrap ${
      isActive
        ? "text-[var(--color-accent)] bg-[var(--accent-bg)] font-bold"
        : "text-[var(--color-text-secondary)] hover:text-[var(--color-text)] hover:bg-[var(--color-surface-secondary)]"
    }`;

  return (
    <header
      className="sd-glass sticky top-0 z-40 w-full border-b"
      style={{
        borderColor: "var(--color-border)",
      }}
    >
      <div
        className="h-[2px] w-full"
        style={{ background: "var(--gradient-sunset-spice)" }}
        aria-hidden="true"
      />
      <div className="max-w-[1440px] mx-auto px-4 md:px-6 lg:px-10">
        {/* Compact Native App Header (< xl): the inline navigation needs the
            full xl width once the signed-in bag and account controls are shown,
            so tablets and small laptops use the drawer instead of a clipped bar. */}
        <div className="flex items-center justify-between h-[58px] xl:hidden">
          <Link
            to="/"
            className="flex items-center gap-2.5 min-w-0 no-underline"
            style={{ color: "inherit" }}
          >
            {logoUrl ? (
              <img
                src={logoUrl}
                alt={restaurantName}
                className="h-9 w-9 rounded-xl object-cover border border-[var(--color-border)] shrink-0"
              />
            ) : (
              <span
                className="grid h-9 w-9 shrink-0 place-items-center rounded-xl text-white shadow-sm"
                style={{ background: "var(--gradient-sunset-spice)" }}
              >
                <Utensils size={17} strokeWidth={2.2} />
              </span>
            )}
            <span className="flex flex-col leading-none min-w-0">
              <span
                className="text-[10px] font-bold tracking-[0.18em] uppercase"
                style={{ color: "var(--color-accent)" }}
              >
                Accra Kitchen
              </span>
              <span
                className="font-display text-base font-extrabold truncate"
                style={{ color: "var(--color-text)" }}
              >
                {restaurantName}
              </span>
            </span>
          </Link>

          <div className="flex items-center gap-1.5 shrink-0">
            {signedIn && <OrderBagButton itemCount={bagCount} onClick={onOpenBag} />}
            <NotificationBell />
            <Tooltip label="Customer account">
              <Link
                to="/account"
                aria-label="Customer account"
                className="grid h-10 w-10 place-items-center rounded-full border transition-colors hover:border-[var(--color-accent)]"
                style={{
                  color: "var(--color-text-secondary)",
                  background: "var(--color-surface-secondary)",
                  borderColor: "var(--color-border)",
                }}
              >
                <CustomerAvatar src={customer?.profile_photo_url} name={customer?.name} size="sm" className="border-0" />
              </Link>
            </Tooltip>
            <Tooltip label="Open navigation menu">
              <button
                type="button"
                onClick={onOpenNav}
                className="flex items-center justify-center w-10 h-10 rounded-full transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
                style={{
                  color: "var(--color-text)",
                  background: "var(--color-surface-secondary)",
                  border: "1px solid var(--color-border)",
                  outlineColor: "var(--color-accent)",
                }}
                aria-label="Open navigation menu"
                aria-haspopup="dialog"
              >
                <Menu size={18} />
              </button>
            </Tooltip>
          </div>
        </div>

        {/* Desktop Header (xl+) */}
        <div className="hidden xl:flex items-center justify-between h-[72px] gap-6">
          <Link
            to="/"
            className="flex items-center gap-3 leading-none no-underline flex-shrink-0 group"
            style={{ color: "inherit" }}
          >
            {logoUrl ? (
              <img
                src={logoUrl}
                alt={restaurantName}
                className="h-10 w-10 rounded-xl object-cover border border-[var(--color-border)]"
              />
            ) : (
              <span
                className="grid h-10 w-10 place-items-center rounded-xl text-white shadow-sm transition-transform group-hover:scale-105"
                style={{ background: "var(--gradient-sunset-spice)" }}
              >
                <Utensils size={19} strokeWidth={2.2} />
              </span>
            )}
            <span className="flex flex-col leading-none">
              <span
                className="text-[10px] font-bold tracking-[0.2em] uppercase"
                style={{ color: "var(--color-accent)" }}
              >
                Fine Dining &amp; Delivery
              </span>
              <span
                className="font-display text-xl font-extrabold"
                style={{ color: "var(--color-text)" }}
              >
                {restaurantName}
              </span>
            </span>
          </Link>

          <nav className="sd-header-nav flex items-center gap-1 flex-1 justify-center min-w-0">
            {publicNavLinks.map(({ to, label, end }) => (
              <NavLink key={to} to={to} end={end} className={navLinkClass}>
                {label}
              </NavLink>
            ))}
          </nav>

          <div className="flex items-center gap-2.5 flex-shrink-0">
            <NotificationBell />
            <ThemeToggle />
            {signedIn && <OrderBagButton itemCount={bagCount} onClick={onOpenBag} withLabel />}
            <Link
              to="/account"
              className="inline-flex min-h-10 items-center gap-2 rounded-full border border-[var(--color-border)] bg-[var(--color-surface-secondary)] px-3.5 text-sm font-semibold text-[var(--color-text)] hover:border-[var(--color-accent)] transition-colors no-underline"
              aria-label="Customer account"
            >
              <CustomerAvatar src={customer?.profile_photo_url} name={customer?.name} size="xs" className="border-0" />
              <span className="hidden 2xl:inline">Account</span>
            </Link>
            <Link to="/delivery" className="btn-accent !min-h-10 !px-4 !py-2 !text-xs">
              <ShoppingBag size={15} />
              <span>Order Now</span>
            </Link>
          </div>
        </div>
      </div>
    </header>
  );
}
