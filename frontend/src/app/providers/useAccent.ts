import { useContext } from "react";
import { AccentContext } from "./AccentContext";

export function useAccent() {
  const context = useContext(AccentContext);

  if (!context) {
    throw new Error("useAccent must be used inside AccentProvider.");
  }

  return context;
}
