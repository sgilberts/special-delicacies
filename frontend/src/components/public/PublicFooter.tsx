import { Link } from "react-router-dom";
import { MapPin, Phone, Mail, Clock, ArrowUpRight } from "lucide-react";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import { assetUrl } from "@/lib/assetUrl";

const quickLinks = [
  { to: "/", label: "Home" },
  { to: "/menu", label: "Our Menu" },
  { to: "/gallery", label: "Gallery" },
  { to: "/about", label: "About Us" },
  { to: "/contact", label: "Contact" },
];

const CURRENT_YEAR = new Date().getFullYear();

export default function PublicFooter() {
  const { content } = useRestaurantContent();
  const logoUrl = assetUrl(content.restaurant_logo);

  return (
    <footer className="mt-auto border-t border-[var(--color-border)] bg-[var(--color-surface-secondary)]">
      <div className="sd-container py-12 md:py-16">
        <div className="grid grid-cols-1 gap-10 md:grid-cols-2 lg:grid-cols-4">
          {/* Brand */}
          <div className="lg:col-span-1">
            <Link to="/" className="mb-4 flex items-center gap-2.5 no-underline" style={{ color: "inherit" }}>
              {logoUrl ? (
                <img src={logoUrl} alt="" className="h-10 w-10 rounded-[var(--radius-md)] object-contain" />
              ) : (
                <span
                  className="grid h-10 w-10 place-items-center rounded-[var(--radius-md)] font-display text-sm font-extrabold"
                  style={{ backgroundImage: "var(--gradient-sunset-spice)", color: "var(--color-on-accent)" }}
                  aria-hidden="true"
                >
                  SD
                </span>
              )}
              <span className="flex flex-col leading-none">
                <span className="sd-eyebrow" style={{ fontSize: "9px", letterSpacing: "0.22em" }}>Special</span>
                <span className="font-display text-xl font-extrabold tracking-[-0.4px]" style={{ color: "var(--color-text)" }}>
                  {content.restaurant_name || "Delicacies"}
                </span>
              </span>
            </Link>
            <p className="sd-body max-w-xs text-[var(--color-text-secondary)]">
              Fine dining and takeaway crafted with passion, fresh ingredients, and flavours that bring people together.
            </p>
            <Link
              to="/delivery"
              className="sd-btn sd-btn--primary sd-btn--sm mt-5"
            >
              Order delivery
              <ArrowUpRight size={15} aria-hidden="true" />
            </Link>
          </div>

          {/* Quick Links */}
          <div>
            <h3 className="sd-label-sm mb-4 uppercase tracking-[0.14em] text-[var(--color-text-secondary)]">Explore</h3>
            <ul className="space-y-1">
              {quickLinks.map(({ to, label }) => (
                <li key={to}>
                  <Link
                    to={to}
                    className="inline-flex min-h-9 items-center text-sm font-medium text-[var(--color-text-secondary)] no-underline transition-colors hover:text-[var(--color-accent)]"
                  >
                    {label}
                  </Link>
                </li>
              ))}
            </ul>
          </div>

          {/* Visit */}
          <div>
            <h3 className="sd-label-sm mb-4 uppercase tracking-[0.14em] text-[var(--color-text-secondary)]">Visit us</h3>
            <ul className="space-y-3">
              <li className="flex items-start gap-3">
                <MapPin size={16} strokeWidth={1.8} className="mt-0.5 flex-shrink-0 text-[var(--color-accent)]" aria-hidden="true" />
                <span className="sd-body text-[var(--color-text-secondary)]">
                  {content.restaurant_address || "100 Gourmet Boulevard, Culinary Quarter"}
                </span>
              </li>
              <li className="flex items-start gap-3">
                <Clock size={16} strokeWidth={1.8} className="mt-0.5 flex-shrink-0 text-[var(--color-accent)]" aria-hidden="true" />
                <span className="sd-body text-[var(--color-text-secondary)]">
                  {content.opening_hours_days || "Monday – Sunday: 11:00 AM – 10:00 PM"}
                </span>
              </li>
            </ul>
          </div>

          {/* Contact */}
          <div>
            <h3 className="sd-label-sm mb-4 uppercase tracking-[0.14em] text-[var(--color-text-secondary)]">Talk to us</h3>
            <ul className="space-y-3">
              <li className="flex items-center gap-3">
                <Phone size={16} strokeWidth={1.8} className="flex-shrink-0 text-[var(--color-accent)]" aria-hidden="true" />
                <a
                  href={`tel:${(content.restaurant_phone || "+233301234567").replace(/\s/g, "")}`}
                  className="sd-body text-[var(--color-text-secondary)] no-underline hover:text-[var(--color-accent)]"
                >
                  {content.restaurant_phone || "+233 30 123 4567"}
                </a>
              </li>
              <li className="flex items-center gap-3">
                <Mail size={16} strokeWidth={1.8} className="flex-shrink-0 text-[var(--color-accent)]" aria-hidden="true" />
                <a
                  href={`mailto:${content.restaurant_email || "contact@special-delicacies.local"}`}
                  className="sd-body break-all text-[var(--color-text-secondary)] no-underline hover:text-[var(--color-accent)]"
                >
                  {content.restaurant_email || "contact@special-delicacies.local"}
                </a>
              </li>
            </ul>
          </div>
        </div>

        <div className="mt-10 flex flex-col items-center justify-between gap-4 border-t border-[var(--color-border)] pt-6 md:flex-row">
          <p className="sd-label-sm text-[var(--color-text-secondary)]">
            © {CURRENT_YEAR} {content.restaurant_name || "Special Delicacies"}. All rights reserved.
          </p>
          <div className="flex items-center gap-4 text-xs text-[var(--color-text-secondary)]">
            <span>Fine Dining &amp; Takeaway</span>
            <span aria-hidden="true">•</span>
            <Link
              to="/admin"
              className="inline-flex min-h-9 items-center rounded-full px-2 font-semibold no-underline transition-colors hover:text-[var(--color-accent)]"
            >
              Staff Portal
            </Link>
          </div>
        </div>
      </div>
    </footer>
  );
}
