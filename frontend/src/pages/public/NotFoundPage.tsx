import { useEffect } from "react";
import { Link, useLocation } from "react-router-dom";
import { Compass } from "lucide-react";

export default function NotFoundPage() {
  const { pathname } = useLocation();

  useEffect(() => {
    document.title = "Page not found | Special Delicacies";
  }, []);

  return (
    <main
      className="flex min-h-screen flex-col items-center justify-center gap-5 px-6 py-16 text-center"
      style={{ background: "var(--color-background)", color: "var(--color-text)" }}
    >
      <Compass size={48} strokeWidth={1.5} style={{ color: "var(--color-accent)" }} />
      <p
        className="text-sm font-semibold uppercase tracking-[0.2em]"
        style={{ color: "var(--color-text-secondary)" }}
      >
        404 — Page not found
      </p>
      <h1 className="text-2xl font-bold sm:text-3xl">We could not find that page</h1>
      <p
        className="max-w-md break-words text-sm"
        style={{ color: "var(--color-text-secondary)" }}
      >
        <span className="font-mono">{pathname}</span> does not exist, or it has moved. Check the
        address, or start again from the home page.
      </p>
      <div className="mt-2 flex flex-wrap items-center justify-center gap-3">
        <Link to="/" className="btn-accent px-5 py-2 text-sm font-semibold">
          Back to home
        </Link>
        <Link to="/menu" className="btn-ghost px-5 py-2 text-sm font-semibold">
          View the menu
        </Link>
      </div>
    </main>
  );
}
