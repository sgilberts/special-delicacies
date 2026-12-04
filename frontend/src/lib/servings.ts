/**
 * Serving-size rules for a reference recipe.
 *
 * The backend rescales the ingredient quantities; the browser only decides
 * which cover count to request. The same bounds are enforced on both sides
 * (CulinaryIntelligenceService::MAX_SERVINGS), so an out-of-range value is
 * clamped here and rejected there.
 */

export const SERVING_MIN = 1;
export const SERVING_MAX = 60;

export function clampServings(value: number): number {
  if (!Number.isFinite(value)) return SERVING_MIN;
  return Math.min(SERVING_MAX, Math.max(SERVING_MIN, Math.round(value)));
}

export function stepServings(current: number, delta: number): number {
  const base = Number.isFinite(current) ? current : SERVING_MIN;
  return clampServings(base + delta);
}

export function canStepServings(current: number, delta: number): boolean {
  return stepServings(current, delta) !== clampServings(current);
}
