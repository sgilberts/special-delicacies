import assert from "node:assert/strict";
import test from "node:test";
import { buildAccentTokens, normalizeHex, readableInk, relativeLuminance } from "../src/lib/color.ts";

// The theme tokens the whole application consumes. A brand colour an
// administrator saves must still produce readable text in Light and Dark.

const BRAND_COLOURS = ["#bd7048", "#b8860b", "#15803d", "#b91c1c", "#1d4ed8", "#7e22ce", "#000000", "#ffffff", "#ffff00"];

function contrast(a, b) {
  const la = relativeLuminance(a);
  const lb = relativeLuminance(b);
  const lighter = Math.max(la, lb);
  const darker = Math.min(la, lb);
  return (lighter + 0.05) / (darker + 0.05);
}

test("hex values are normalised or rejected", () => {
  assert.equal(normalizeHex("#ABC"), "#aabbcc");
  assert.equal(normalizeHex("B86"), "#bb8866");
  assert.equal(normalizeHex("#2A1E17"), "#2a1e17");
  assert.equal(normalizeHex("not-a-colour"), null);
  assert.equal(normalizeHex(""), null);
});

test("accent buttons keep readable ink in light and dark mode", () => {
  for (const mode of ["light", "dark"]) {
    for (const colour of BRAND_COLOURS) {
      const tokens = buildAccentTokens(colour, mode);
      assert.equal(tokens.onAccent, readableInk(tokens.accent), `${colour} (${mode}) ink`);
      const ratio = contrast(tokens.onAccent, tokens.accent);
      assert.ok(ratio >= 4.5, `${colour} (${mode}) contrast ${ratio.toFixed(2)} should be at least 4.5`);
    }
  }
});

test("the primary ink stays dark on light surfaces and light on dark surfaces", () => {
  for (const colour of BRAND_COLOURS) {
    const light = buildAccentTokens(colour, "light");
    const dark = buildAccentTokens(colour, "dark");

    assert.ok(relativeLuminance(light.primary) < 0.2, `${colour} light primary should be dark ink`);
    assert.ok(relativeLuminance(dark.primary) > 0.5, `${colour} dark primary should be light ink`);
  }
});

test("a brand accent always differs visibly from the page background", () => {
  const backgrounds = { light: "#faf7f2", dark: "#14110f" };

  for (const mode of ["light", "dark"]) {
    for (const colour of BRAND_COLOURS) {
      const tokens = buildAccentTokens(colour, mode);
      assert.ok(contrast(tokens.accent, backgrounds[mode]) >= 3, `${colour} (${mode}) should stand out from the background`);
    }
  }
});
