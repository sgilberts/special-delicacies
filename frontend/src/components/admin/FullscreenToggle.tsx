import { useCallback, useEffect, useState } from "react";
import { Maximize, Minimize } from "lucide-react";
import { headerControlClass } from "./headerControlStyles";

const PREF_KEY = "special-delicacies-fullscreen";

type FullscreenDocument = Document & {
  webkitFullscreenElement?: Element | null;
  webkitExitFullscreen?: () => Promise<void> | void;
};

type FullscreenElement = HTMLElement & {
  webkitRequestFullscreen?: () => Promise<void> | void;
};

function isFullscreenActive(): boolean {
  const doc = document as FullscreenDocument;
  return Boolean(doc.fullscreenElement ?? doc.webkitFullscreenElement);
}

function isFullscreenSupported(): boolean {
  const element = document.documentElement as FullscreenElement;
  return (
    typeof element.requestFullscreen === "function" ||
    typeof element.webkitRequestFullscreen === "function"
  );
}

async function enterFullscreen(): Promise<boolean> {
  const element = document.documentElement as FullscreenElement;

  try {
    if (typeof element.requestFullscreen === "function") {
      await element.requestFullscreen();
    } else {
      await element.webkitRequestFullscreen?.();
    }
    return true;
  } catch {
    return false;
  }
}

async function exitFullscreen(): Promise<void> {
  const doc = document as FullscreenDocument;

  try {
    if (typeof doc.exitFullscreen === "function") {
      await doc.exitFullscreen();
    } else {
      await doc.webkitExitFullscreen?.();
    }
  } catch {
    // The browser already left full screen.
  }
}

function readPreference(): boolean {
  try {
    return localStorage.getItem(PREF_KEY) === "true";
  } catch {
    return false;
  }
}

function writePreference(value: boolean) {
  try {
    localStorage.setItem(PREF_KEY, String(value));
  } catch {
    // Ignore unavailable storage.
  }
}

/**
 * Header full-screen control. The choice is remembered, so a page reload (which
 * the browser always answers by leaving full screen) restores it on the user's
 * next interaction — the gesture browsers require.
 */
export default function FullscreenToggle() {
  const [supported] = useState(isFullscreenSupported);
  const [active, setActive] = useState(isFullscreenActive);

  useEffect(() => {
    const sync = () => {
      const next = isFullscreenActive();
      setActive(next);
      writePreference(next);
    };

    document.addEventListener("fullscreenchange", sync);
    document.addEventListener("webkitfullscreenchange", sync);

    return () => {
      document.removeEventListener("fullscreenchange", sync);
      document.removeEventListener("webkitfullscreenchange", sync);
    };
  }, []);

  useEffect(() => {
    if (!supported || active || !readPreference()) return;

    const restore = (event: Event) => {
      const target = event.target as HTMLElement | null;
      // The control runs its own toggle, which is the same request.
      if (target?.closest("[data-fullscreen-toggle]")) return;

      window.removeEventListener("pointerdown", restore, true);
      window.removeEventListener("keydown", restore, true);
      void enterFullscreen();
    };

    window.addEventListener("pointerdown", restore, true);
    window.addEventListener("keydown", restore, true);

    return () => {
      window.removeEventListener("pointerdown", restore, true);
      window.removeEventListener("keydown", restore, true);
    };
  }, [supported, active]);

  const toggle = useCallback(async () => {
    if (isFullscreenActive()) {
      await exitFullscreen();
      return;
    }

    await enterFullscreen();
  }, []);

  if (!supported) return null;

  return (
    <button
      type="button"
      data-fullscreen-toggle
      onClick={() => void toggle()}
      className={headerControlClass}
      style={{
        background: "var(--color-surface-secondary)",
        borderColor: "var(--color-border)",
        color: "var(--color-text-secondary)",
      }}
      aria-pressed={active}
      aria-label={active ? "Exit full screen" : "Enter full screen"}
      title={active ? "Exit full screen" : "Full screen"}
    >
      {active ? <Minimize className="h-5 w-5" aria-hidden="true" /> : <Maximize className="h-5 w-5" aria-hidden="true" />}
    </button>
  );
}
