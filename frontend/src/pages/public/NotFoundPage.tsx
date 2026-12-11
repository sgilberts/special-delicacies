import { Link } from "react-router-dom";
import { motion, useReducedMotion } from "framer-motion";
import { ArrowLeft, Utensils } from "lucide-react";
import ThemeToggle from "@/components/public/ThemeToggle";
import { MotionPage, SD_SPRING } from "@/components/ui/MotionPrimitives";

export default function NotFoundPage() {
  const reduce = useReducedMotion();

  return (
    <MotionPage className="min-h-[75vh] flex flex-col items-center justify-center px-6 py-12 text-center">
      <div className="pub-card sd-glass max-w-lg w-full p-8 sm:p-10 space-y-5 shadow-[var(--shadow)]">
        <div className="flex justify-end">
          <ThemeToggle />
        </div>
        <motion.span
          initial={reduce ? false : { scale: 0.85, opacity: 0 }}
          animate={{ scale: 1, opacity: 1 }}
          transition={SD_SPRING}
          className="mx-auto grid h-16 w-16 place-items-center rounded-2xl text-white shadow-lg"
          style={{ background: "var(--gradient-sunset-spice)" }}
        >
          <Utensils size={26} />
        </motion.span>
        <div>
          <p className="text-xs font-bold uppercase tracking-[0.2em] text-[var(--color-accent)]">404 Error</p>
          <h1 className="font-display mt-2 text-3xl sm:text-4xl font-extrabold text-[var(--color-text)]">Page not found</h1>
          <p className="mt-2 text-sm leading-relaxed text-[var(--color-text-secondary)]">
            The page you requested could not be found. Return to the main storefront or explore our freshly cooked Ghanaian menu.
          </p>
        </div>
        <div className="pt-2 flex flex-wrap gap-3 justify-center">
          <Link to="/" className="btn-accent">
            <ArrowLeft size={16} /> Back to Home
          </Link>
          <Link to="/menu" className="btn-ghost">Explore Menu</Link>
        </div>
      </div>
    </MotionPage>
  );
}
