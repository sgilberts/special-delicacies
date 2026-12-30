import { useMemo, type ReactNode } from "react";
import { toLeaves, type BookletMode, type BookletPage } from "@/lib/menuBooklet";
import "./menuBooklet.css";

interface FlipBookProps {
  pages: BookletPage[];
  /** How many leaves are already turned; the next leaf is the one on the right. */
  turned: number;
  mode: BookletMode;
  pageWidth: number;
  pageHeight: number;
  fontSize: number;
  reduceMotion: boolean;
  onNext: () => void;
  onPrev: () => void;
  renderPage: (page: BookletPage) => ReactNode;
}

/**
 * A physical booklet: leaves hinged on the spine, each with a printed front and
 * back. Turning a leaf rotates it in 3D around the spine while the next spread
 * waits underneath, so the paper always hides and then reveals the right page.
 */
export default function FlipBook({
  pages,
  turned,
  mode,
  pageWidth,
  pageHeight,
  fontSize,
  reduceMotion,
  onNext,
  onPrev,
  renderPage,
}: FlipBookProps) {
  const leaves = useMemo(() => toLeaves(pages, mode), [pages, mode]);
  const bookWidth = mode === "spread" ? pageWidth * 2 : pageWidth;
  // A closed booklet rests centred on the table, then opens into a spread.
  const closed = mode === "spread" && turned === 0;

  return (
    <div
      className={`mb-book${reduceMotion ? " mb-book--reduced" : ""}`}
      data-closed={closed ? "true" : "false"}
      style={{
        width: bookWidth,
        height: pageHeight,
        fontSize,
        // Relative offset (not a margin) so the cover really lands centred.
        left: closed ? -pageWidth / 2 : 0,
      }}
    >
      <div className="mb-book__shadow" aria-hidden="true" />

      {leaves.map((leaf, index) => {
        const flipped = index < turned;
        const canAdvance = index === turned;
        const canGoBack = index === turned - 1;
        const reachable = canAdvance || canGoBack;
        return (
          <div
            key={leaf.front.key}
            className={`mb-leaf mb-leaf--${mode}`}
            data-flipped={flipped ? "true" : "false"}
            style={{
              zIndex: flipped ? 100 + index : leaves.length - index,
              pointerEvents: reachable ? "auto" : "none",
            }}
            // A leaf that is not on show must not hold keyboard focus either.
            inert={!reachable}
          >
            <div
              className="mb-face mb-face--front"
              onClick={canAdvance ? onNext : undefined}
              aria-hidden={!canAdvance}
            >
              {renderPage(leaf.front)}
              <div className="mb-shade" aria-hidden="true" />
            </div>
            <div
              className="mb-face mb-face--back"
              onClick={canGoBack ? onPrev : undefined}
              aria-hidden={!canGoBack}
            >
              {leaf.back ? renderPage(leaf.back) : <div className="mb-page" />}
              <div className="mb-shade" aria-hidden="true" />
            </div>
          </div>
        );
      })}

      {mode === "spread" && <div className="mb-spine" aria-hidden="true" />}
    </div>
  );
}
