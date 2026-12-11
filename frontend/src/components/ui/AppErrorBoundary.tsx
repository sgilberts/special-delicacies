import { Component, type ErrorInfo, type ReactNode } from "react";
import { AlertTriangle, RefreshCw } from "lucide-react";

interface AppErrorBoundaryProps {
  children: ReactNode;
}

interface AppErrorBoundaryState {
  error: Error | null;
}

/**
 * The last line of defence against a blank screen.
 *
 * React unmounts the whole tree when a render error goes uncaught, which leaves
 * the visitor staring at an empty document until they reload — and if the same
 * error happens again, the reload is blank too. This boundary keeps a usable,
 * branded recovery screen in that spot, with a way to retry the render (the
 * usual cure for a transient failure, such as a chunk that failed to arrive)
 * or to reload the document.
 */
export default class AppErrorBoundary extends Component<AppErrorBoundaryProps, AppErrorBoundaryState> {
  state: AppErrorBoundaryState = { error: null };

  static getDerivedStateFromError(error: Error): AppErrorBoundaryState {
    return { error };
  }

  componentDidCatch(error: Error, info: ErrorInfo): void {
    // Keep the failure visible to the console / error tooling instead of hiding it.
    console.error("Unhandled application error", error, info.componentStack);
  }

  private retry = (): void => {
    this.setState({ error: null });
  };

  private reload = (): void => {
    window.location.reload();
  };

  private goHome = (): void => {
    window.location.assign("/");
  };

  render(): ReactNode {
    const { error } = this.state;
    if (!error) return this.props.children;

    return (
      <div
        role="alert"
        className="flex min-h-screen items-center justify-center bg-[var(--color-background)] px-4 py-10 text-[var(--color-text)]"
      >
        <div className="w-full max-w-lg rounded-3xl border border-[var(--color-border)] bg-[var(--color-surface)] p-7 shadow-[var(--shadow-lg)]">
          <div className="flex items-start gap-3">
            <span className="grid h-11 w-11 shrink-0 place-items-center rounded-2xl border border-[var(--accent-border)] bg-[var(--accent-bg)] text-[var(--color-accent)]">
              <AlertTriangle className="h-5 w-5" aria-hidden="true" />
            </span>
            <div>
              <h1 className="font-display text-xl font-extrabold tracking-tight">This screen did not finish loading</h1>
              <p className="mt-2 text-sm leading-relaxed text-[var(--color-text-secondary)]">
                The page hit an unexpected problem. Your data is safe — try again, or reload the page.
              </p>
            </div>
          </div>

          <div className="mt-6 flex flex-wrap gap-2">
            <button
              type="button"
              onClick={this.retry}
              className="btn-accent inline-flex min-h-11 items-center gap-2 rounded-xl px-4 text-sm font-bold"
            >
              <RefreshCw className="h-4 w-4" aria-hidden="true" /> Try again
            </button>
            <button
              type="button"
              onClick={this.reload}
              className="inline-flex min-h-11 items-center gap-2 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-4 text-sm font-semibold text-[var(--color-text)] transition-colors hover:border-[var(--color-accent)] hover:text-[var(--color-accent)]"
            >
              Reload page
            </button>
            <button
              type="button"
              onClick={this.goHome}
              className="inline-flex min-h-11 items-center rounded-xl px-3 text-sm font-semibold text-[var(--color-text-secondary)] transition-colors hover:text-[var(--color-accent)]"
            >
              Back to home
            </button>
          </div>

          <p className="mt-5 break-words text-[11px] leading-relaxed text-[var(--color-text-secondary)]">
            {error.message || "Unknown error"}
          </p>
        </div>
      </div>
    );
  }
}
