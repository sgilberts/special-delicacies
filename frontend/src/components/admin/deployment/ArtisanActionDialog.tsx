import { useEffect, useRef, useState, type FormEvent } from "react";
import { AlertTriangle, LoaderCircle, Terminal, X } from "lucide-react";

export interface ArtisanAction {
  key: string;
  label: string;
  command: string;
  confirmation: string;
  detail: string;
}

interface ArtisanActionDialogProps {
  action: ArtisanAction;
  running: boolean;
  onClose: () => void;
  onConfirm: (confirmation: string) => void;
}

export default function ArtisanActionDialog({ action, running, onClose, onConfirm }: ArtisanActionDialogProps) {
  const [phrase, setPhrase] = useState("");
  const inputRef = useRef<HTMLInputElement | null>(null);
  const typed = phrase.trim();
  const matches = typed === action.confirmation;
  const showMismatch = typed.length > 0 && !matches;

  useEffect(() => {
    inputRef.current?.focus();
  }, [action.key]);

  useEffect(() => {
    function handleKeyDown(event: KeyboardEvent) {
      if (event.key === "Escape" && !running) onClose();
    }
    window.addEventListener("keydown", handleKeyDown);
    return () => window.removeEventListener("keydown", handleKeyDown);
  }, [running, onClose]);

  function submit(event: FormEvent) {
    event.preventDefault();
    if (matches && !running) onConfirm(action.confirmation);
  }

  return (
    <div
      className="sd-overlay z-[100]"
      role="presentation"
      onMouseDown={(event) => {
        if (event.target === event.currentTarget && !running) onClose();
      }}
    >
      <form
        role="dialog"
        aria-modal="true"
        aria-labelledby="artisan-action-title"
        aria-describedby="artisan-action-description"
        className="sd-sheet max-w-md"
        onClick={(event) => event.stopPropagation()}
        onSubmit={submit}
      >
        <div className="sd-sheet__handle" aria-hidden="true" />
        <div className="sd-sheet__header">
          <h2 id="artisan-action-title" className="sd-headline-sm flex-1">{action.label}</h2>
          <button type="button" onClick={onClose} disabled={running} className="sd-btn sd-btn--ghost sd-btn--icon" aria-label="Close">
            <X size={18} />
          </button>
        </div>

        <div className="sd-sheet__body">
          <div className="mb-4 grid h-12 w-12 place-items-center rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_12%,transparent)] text-[var(--color-danger)]">
            <AlertTriangle size={23} aria-hidden="true" />
          </div>

          <p id="artisan-action-description" className="sd-body text-[var(--color-text-secondary)]">
            {action.detail} This runs on the live backend, so only continue if you intend to change it now.
          </p>

          <div className="mt-4 flex items-start gap-2 rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface-secondary)] p-3">
            <Terminal size={15} className="mt-0.5 shrink-0 text-[var(--color-accent)]" aria-hidden="true" />
            <code className="break-all font-mono text-xs text-[var(--color-text)]">{action.command}</code>
          </div>

          <label className="sd-field mt-4">
            <span className="sd-field-label">Type {action.confirmation} to confirm</span>
            <input
              ref={inputRef}
              value={phrase}
              onChange={(event) => setPhrase(event.target.value)}
              placeholder={action.confirmation}
              autoCapitalize="characters"
              autoCorrect="off"
              spellCheck={false}
              disabled={running}
              aria-invalid={showMismatch}
              aria-describedby={showMismatch ? "artisan-action-hint" : undefined}
              className="sd-input font-mono text-sm"
            />
          </label>
          <p id="artisan-action-hint" className={`mt-2 text-xs ${showMismatch ? "text-[var(--color-danger)]" : "text-[var(--color-text-secondary)]"}`}>
            {showMismatch
              ? `The phrase must read exactly “${action.confirmation}”.`
              : "The confirmation phrase is case sensitive."}
          </p>
        </div>

        <div className="sd-sheet__footer justify-end">
          <button type="button" onClick={onClose} disabled={running} className="sd-btn sd-btn--secondary">Cancel</button>
          <button type="submit" disabled={!matches || running} className="sd-btn sd-btn--danger">
            {running ? <LoaderCircle size={16} className="animate-spin" /> : <Terminal size={16} />}
            {running ? "Running…" : "Run command"}
          </button>
        </div>
      </form>
    </div>
  );
}
