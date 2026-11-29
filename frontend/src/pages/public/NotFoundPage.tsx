import { ArrowLeft, Compass, Home } from "lucide-react";
import { Link, useLocation, useNavigate } from "react-router-dom";

/**
 * The not-found experience for an unknown frontend path.
 *
 * It never reveals which internal routes exist, keeps the design tokens so it
 * follows Light, Dark and System themes, and gives the visitor a way back to
 * wherever they came from plus the dashboard of the portal they were in.
 */
export default function NotFoundPage() {
  const location = useLocation();
  const navigate = useNavigate();

  const portal = location.pathname.startsWith("/admin")
    ? { label: "Return to dashboard", to: "/admin" }
    : location.pathname.startsWith("/account")
      ? { label: "Return to my account", to: "/account" }
      : { label: "Return to homepage", to: "/" };

  return (
    <div className="flex min-h-[70vh] w-full items-center justify-center bg-[var(--color-background)] px-4 py-12">
      <div
        className="w-full max-w-lg rounded-2xl border bg-[var(--color-surface)] p-6 text-center shadow-sm sm:p-10"
        style={{ borderColor: "var(--color-border)" }}
      >
        <span
          className="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl"
          style={{ background: "var(--color-surface-secondary)", color: "var(--color-accent)" }}
        >
          <Compass className="h-7 w-7" />
        </span>

        <p className="mt-5 text-xs font-bold uppercase tracking-widest" style={{ color: "var(--color-accent)" }}>
          Error 404
        </p>
        <h1 className="mt-2 text-2xl font-extrabold tracking-tight text-[var(--color-text)] sm:text-3xl">
          This page could not be found
        </h1>
        <p className="mt-3 text-sm leading-relaxed text-[var(--color-text-secondary)] sm:text-base">
          The address may be mistyped, or the page may have moved. Use the links below to continue.
        </p>

        <div className="mt-6 flex flex-col gap-2 sm:flex-row sm:justify-center">
          <button
            type="button"
            onClick={() => navigate(-1)}
            className="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border px-4 text-sm font-bold text-[var(--color-text)] transition-colors hover:bg-[var(--color-surface-secondary)]"
            style={{ borderColor: "var(--color-border)" }}
          >
            <ArrowLeft className="h-4 w-4" /> Go back
          </button>
          <Link
            to={portal.to}
            className="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl px-4 text-sm font-bold text-white transition-opacity hover:opacity-90"
            style={{ background: "var(--color-accent)" }}
          >
            <Home className="h-4 w-4" /> {portal.label}
          </Link>
        </div>
      </div>
    </div>
  );
}
