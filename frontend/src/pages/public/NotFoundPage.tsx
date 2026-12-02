import { useEffect } from "react";
import { Link, useLocation } from "react-router-dom";
import { Compass } from "lucide-react";

export default function NotFoundPage() {
  const { pathname } = useLocation();

  useEffect(() => {
    document.title = "Page not found | Special Delicacies";
  }, []);

  return (
    <main className="flex min-h-screen w-full flex-col bg-[var(--color-background)]">
      <div className="sd-container sd-section flex flex-1 flex-col items-center justify-center text-center">
        <div
          className="mb-6 grid h-16 w-16 place-items-center rounded-full"
          style={{ background: "var(--color-surface-secondary)", color: "var(--color-accent)" }}
        >
          <Compass size={32} strokeWidth={1.5} />
        </div>
        <span className="sd-eyebrow">404 — Page not found</span>
        <h1 className="sd-display mt-2 max-w-xl text-[var(--color-text)]">
          We could not find that page
        </h1>
        <p className="sd-body-lg mt-3 max-w-md break-words text-[var(--color-text-secondary)]">
          <span className="font-mono">{pathname}</span> does not exist, or it has moved. Check the
          address, or start again from the home page.
        </p>
        <div className="mt-8 flex flex-wrap items-center justify-center gap-3">
          <Link to="/" className="sd-btn sd-btn--primary sd-btn--lg">
            Back to home
          </Link>
          <Link to="/menu" className="sd-btn sd-btn--secondary sd-btn--lg">
            View the menu
          </Link>
        </div>
      </div>
    </main>
  );
}
