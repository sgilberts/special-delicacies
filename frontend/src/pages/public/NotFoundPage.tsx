import { Link } from "react-router-dom";
import { Utensils } from "lucide-react";

export default function NotFoundPage() {
  return (
    <div className="min-h-[70vh] flex flex-col items-center justify-center px-6 text-center">
      <span
        className="mb-4 grid h-14 w-14 place-items-center rounded-2xl text-white shadow-md"
        style={{ background: "var(--gradient-sunset-spice)" }}
      >
        <Utensils size={24} />
      </span>
      <p className="text-xs font-bold uppercase tracking-[0.2em] text-[var(--color-accent)]">404 Error</p>
      <h1 className="font-display mt-2 text-3xl font-extrabold text-[var(--color-text)]">Page not found</h1>
      <p className="mt-2 max-w-md text-sm text-[var(--color-text-secondary)]">
        The page you requested could not be found. Return to the main site or explore our menu.
      </p>
      <div className="mt-6 flex flex-wrap gap-3 justify-center">
        <Link to="/" className="btn-accent">Back to Home</Link>
        <Link to="/menu" className="btn-ghost">View Menu</Link>
      </div>
    </div>
  );
}
