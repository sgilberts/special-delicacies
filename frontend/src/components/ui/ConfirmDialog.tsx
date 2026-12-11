import React, { createContext, useCallback, useContext, useState } from "react";
import { AnimatePresence, motion, useReducedMotion } from "framer-motion";
import { AlertTriangle, X } from "lucide-react";

interface ConfirmOptions {
  title: string;
  message: string;
  confirmLabel?: string;
  tone?: "danger" | "primary";
}

interface PromptOptions {
  title: string;
  message: string;
  label: string;
  placeholder?: string;
  confirmLabel?: string;
  tone?: "danger" | "primary";
}

interface PendingConfirm extends ConfirmOptions {
  resolve: (confirmed: boolean) => void;
}

interface PendingPrompt extends PromptOptions {
  resolve: (value: string | null) => void;
}

const ConfirmContext = createContext<((options: ConfirmOptions) => Promise<boolean>) | null>(null);
const PromptContext = createContext<((options: PromptOptions) => Promise<string | null>) | null>(null);

export function useConfirm() {
  const confirm = useContext(ConfirmContext);
  if (!confirm) throw new Error("useConfirm must be used inside ConfirmProvider");
  return confirm;
}

export function usePrompt() {
  const prompt = useContext(PromptContext);
  if (!prompt) throw new Error("usePrompt must be used inside ConfirmProvider");
  return prompt;
}

export function ConfirmProvider({ children }: { children: React.ReactNode }) {
  const reduce = useReducedMotion();
  const [pending, setPending] = useState<PendingConfirm | null>(null);
  const [pendingPrompt, setPendingPrompt] = useState<PendingPrompt | null>(null);
  const [promptValue, setPromptValue] = useState("");

  const confirm = useCallback((options: ConfirmOptions) => new Promise<boolean>((resolve) => {
    setPending({ ...options, resolve });
  }), []);
  const prompt = useCallback((options: PromptOptions) => new Promise<string | null>((resolve) => {
    setPromptValue("");
    setPendingPrompt({ ...options, resolve });
  }), []);

  const close = (value: boolean) => {
    pending?.resolve(value);
    setPending(null);
  };
  const closePrompt = (value: string | null) => {
    pendingPrompt?.resolve(value);
    setPendingPrompt(null);
    setPromptValue("");
  };

  const tone = pending?.tone ?? pendingPrompt?.tone;
  const title = pending?.title ?? pendingPrompt?.title;
  const message = pending?.message ?? pendingPrompt?.message;
  const confirmLabel = pending?.confirmLabel ?? pendingPrompt?.confirmLabel;

  return (
    <ConfirmContext.Provider value={confirm}>
      <PromptContext.Provider value={prompt}>
        {children}
        <AnimatePresence>
          {(pending || pendingPrompt) && (
            <motion.div
              className="sd-overlay z-[100]"
              role="presentation"
              initial={reduce ? false : { opacity: 0 }}
              animate={{ opacity: 1 }}
              exit={{ opacity: 0 }}
              transition={{ duration: reduce ? 0 : 0.18 }}
              onMouseDown={(event) => event.target === event.currentTarget && (pendingPrompt ? closePrompt(null) : close(false))}
            >
              <motion.section
                role="alertdialog"
                aria-modal="true"
                aria-labelledby="confirm-title"
                aria-describedby="confirm-message"
                className="sd-sheet max-w-md"
                initial={reduce ? false : { opacity: 0, y: 24, scale: 0.96 }}
                animate={{ opacity: 1, y: 0, scale: 1 }}
                exit={reduce ? { opacity: 0 } : { opacity: 0, y: 16, scale: 0.98 }}
                transition={reduce ? { duration: 0 } : { type: "spring", stiffness: 420, damping: 32 }}
                onClick={(event) => event.stopPropagation()}
              >
              <div className="sd-sheet__handle" aria-hidden="true" />
              <div className="sd-sheet__header">
                <h2 id="confirm-title" className="sd-headline-sm flex-1">{title}</h2>
                <button type="button" onClick={() => (pendingPrompt ? closePrompt(null) : close(false))} className="sd-btn sd-btn--ghost sd-btn--icon" aria-label="Close confirmation"><X size={18} /></button>
              </div>
              <div className="sd-sheet__body">
                <div className={`mb-4 grid h-12 w-12 place-items-center rounded-[var(--radius-md)] ${tone === "danger" ? "bg-[color-mix(in_srgb,var(--color-danger)_12%,transparent)] text-[var(--color-danger)]" : "bg-[color-mix(in_srgb,var(--color-accent)_12%,transparent)] text-[var(--color-accent)]"}`}>
                  <AlertTriangle size={23} aria-hidden="true" />
                </div>
                <p id="confirm-message" className="sd-body text-[var(--color-text-secondary)]">{message}</p>
                {pendingPrompt && (
                  <label className="sd-field mt-4">
                    <span className="sd-field-label">{pendingPrompt.label}</span>
                    <input
                      autoFocus
                      value={promptValue}
                      onChange={(event) => setPromptValue(event.target.value)}
                      placeholder={pendingPrompt.placeholder}
                      aria-label={pendingPrompt.label}
                      className="sd-input"
                    />
                  </label>
                )}
              </div>
              <div className="sd-sheet__footer justify-end">
                <button type="button" onClick={() => (pendingPrompt ? closePrompt(null) : close(false))} className="sd-btn sd-btn--secondary">Cancel</button>
                <button
                  type="button"
                  autoFocus={!pendingPrompt}
                  disabled={pendingPrompt ? promptValue.trim().length === 0 : false}
                  onClick={() => (pendingPrompt ? closePrompt(promptValue.trim()) : close(true))}
                  className={`sd-btn ${tone === "danger" ? "sd-btn--danger" : "sd-btn--primary"}`}
                >{confirmLabel || "Confirm"}</button>
              </div>
              </motion.section>
            </motion.div>
          )}
        </AnimatePresence>
      </PromptContext.Provider>
    </ConfirmContext.Provider>
  );
}
