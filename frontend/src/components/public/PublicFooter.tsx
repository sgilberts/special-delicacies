import { Link } from "react-router-dom";
import { MapPin, Phone, Mail, Clock, Utensils, ArrowUpRight } from "lucide-react";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import { useRestaurantName } from "@/hooks/useRestaurantName";
import { useDeploymentAvailability } from "@/hooks/useDeploymentAvailability";
import { DEPLOYMENT_ROUTE, deploymentAvailable } from "@/lib/deploymentVisibility";
import { assetUrl } from "@/lib/assetUrl";

const quickLinks = [
  { to: "/", label: "Home" },
  { to: "/menu", label: "Explore Menu" },
  { to: "/delivery", label: "Delivery & Takeaway" },
  { to: "/reservations", label: "Reservations" },
  { to: "/catering", label: "Event Catering" },
  { to: "/track-order", label: "Track Order" },
  { to: "/gallery", label: "Gallery" },
  { to: "/about", label: "About & Contact" },
];

const CURRENT_YEAR = new Date().getFullYear();

export default function PublicFooter() {
  const { content } = useRestaurantContent();
  const logoUrl = assetUrl(content.restaurant_logo);
  const restaurantName = useRestaurantName();
  // Deployment Settings is a public page while management is enabled; the
  // backend owns that state and the link disappears entirely when it is off.
  const deploymentEnabled = useDeploymentAvailability();

  return (
    <footer
      className="public-footer relative mt-auto border-t text-[#F5EFE6]"
      style={{
        background: "var(--brand-espresso)",
        borderColor: "var(--color-border)",
      }}
    >
      <div
        className="h-1 w-full"
        style={{ background: "var(--gradient-sunset-spice)" }}
        aria-hidden="true"
      />
      <div className="max-w-[1440px] mx-auto px-4 md:px-6 lg:px-10 py-12 md:py-16">
        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-12 gap-10">
          {/* Brand */}
          <div className="lg:col-span-5">
            <div className="flex items-center gap-3 mb-4">
              {logoUrl ? (
                <img src={logoUrl} alt={restaurantName} className="h-11 w-11 rounded-xl object-cover border border-white/15" />
              ) : (
                <span
                  className="grid h-11 w-11 place-items-center rounded-xl text-white shadow-md"
                  style={{ background: "var(--gradient-sunset-spice)" }}
                >
                  <Utensils size={20} />
                </span>
              )}
              <div>
                <span className="block text-[10px] font-bold tracking-[0.22em] uppercase text-[var(--color-highlight)]">
                  Accra · Fine Dining &amp; Delivery
                </span>
                <span className="font-display block text-2xl font-extrabold tracking-tight text-white">
                  {restaurantName}
                </span>
              </div>
            </div>
            <p className="text-sm leading-relaxed text-[#C9BEB3] max-w-md">
              {content.footer_description ||
                "Authentic Ghanaian & Continental cuisine crafted with seasonal ingredients, served in our warm Accra dining room or delivered piping hot to your doorstep."}
            </p>
            <div className="mt-6 flex flex-wrap gap-2.5">
              <Link to="/delivery" className="btn-accent !px-4 !py-2 !text-xs">
                Order Online
                <ArrowUpRight size={14} />
              </Link>
              <Link
                to="/reservations"
                className="inline-flex min-h-10 items-center gap-2 rounded-full border border-white/20 bg-white/5 px-4 py-2 text-xs font-semibold text-white hover:bg-white/10 transition-colors no-underline"
              >
                Book a Table
              </Link>
            </div>
            {[
              { href: content.social_facebook, label: "Facebook" },
              { href: content.social_instagram, label: "Instagram" },
              { href: content.social_tiktok, label: "TikTok" },
              { href: content.social_x, label: "X" },
            ].some((link) => Boolean(link.href)) && (
              <div className="mt-4 flex flex-wrap items-center gap-3 text-xs font-semibold text-[#C9BEB3]">
                {[
                  { href: content.social_facebook, label: "Facebook" },
                  { href: content.social_instagram, label: "Instagram" },
                  { href: content.social_tiktok, label: "TikTok" },
                  { href: content.social_x, label: "X" },
                ].filter((link) => Boolean(link.href)).map((link) => (
                  <a
                    key={link.label}
                    href={link.href as string}
                    target="_blank"
                    rel="noreferrer noopener"
                    className="inline-flex items-center gap-1 text-[var(--color-highlight)] hover:text-white transition-colors no-underline"
                  >
                    {link.label}
                    <ArrowUpRight size={12} />
                  </a>
                ))}
              </div>
            )}
          </div>

          {/* Quick Links */}
          <div className="lg:col-span-3">
            <h3 className="text-xs font-bold uppercase tracking-[0.16em] text-[var(--color-highlight)] mb-4">
              Discover
            </h3>
            <ul className="grid grid-cols-2 md:grid-cols-1 gap-y-2.5 gap-x-4">
              {quickLinks.map(({ to, label }) => (
                <li key={to}>
                  <Link
                    to={to}
                    className="text-sm text-[#C9BEB3] hover:text-white transition-colors no-underline"
                  >
                    {label}
                  </Link>
                </li>
              ))}
            </ul>
          </div>

          {/* Contact Info */}
          <div className="lg:col-span-4">
            <h3 className="text-xs font-bold uppercase tracking-[0.16em] text-[var(--color-highlight)] mb-4">
              Visit &amp; Contact
            </h3>
            <ul className="space-y-3.5 text-sm text-[#C9BEB3]">
              <li className="flex items-start gap-3">
                <span className="grid h-8 w-8 shrink-0 place-items-center rounded-lg bg-white/8 text-[var(--color-highlight)]">
                  <MapPin size={15} />
                </span>
                <span className="pt-1">
                  {content.restaurant_address || "100 Gourmet Boulevard, Culinary Quarter, Accra"}
                </span>
              </li>
              <li className="flex items-center gap-3">
                <span className="grid h-8 w-8 shrink-0 place-items-center rounded-lg bg-white/8 text-[var(--color-highlight)]">
                  <Phone size={15} />
                </span>
                <span>{content.restaurant_phone || "+233 30 123 4567"}</span>
              </li>
              <li className="flex items-center gap-3">
                <span className="grid h-8 w-8 shrink-0 place-items-center rounded-lg bg-white/8 text-[var(--color-highlight)]">
                  <Mail size={15} />
                </span>
                <span>{content.restaurant_email || "contact@special-delicacies.local"}</span>
              </li>
              <li className="flex items-start gap-3">
                <span className="grid h-8 w-8 shrink-0 place-items-center rounded-lg bg-white/8 text-[var(--color-highlight)]">
                  <Clock size={15} />
                </span>
                <span className="pt-1">
                  {content.opening_hours_days || "Monday – Sunday: 11:00 AM – 10:00 PM"}
                </span>
              </li>
            </ul>
          </div>
        </div>

        <div className="mt-10 pt-6 border-t border-white/10 flex flex-col md:flex-row items-center justify-between gap-4 text-xs text-[#A79B8F]">
          <p>{content.footer_copyright || `© ${CURRENT_YEAR} ${restaurantName}. Crafted in Accra.`}</p>
          <div className="flex flex-wrap items-center justify-center gap-x-4 gap-y-2">
            {deploymentAvailable(deploymentEnabled) && (
              <>
                <Link to={DEPLOYMENT_ROUTE} className="hover:text-white transition-colors no-underline">
                  Deployment Settings
                </Link>
                <span>&bull;</span>
              </>
            )}
            <Link to="/account" className="hover:text-white transition-colors no-underline">
              Customer Portal
            </Link>
            <span>&bull;</span>
            <Link to="/admin" className="hover:text-[var(--color-highlight)] transition-colors no-underline font-semibold">
              Staff &amp; Admin Portal
            </Link>
          </div>
        </div>
      </div>
    </footer>
  );
}
