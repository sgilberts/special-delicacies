import { describe, it } from "node:test";
import assert from "node:assert/strict";
import {
  calculateBagSummary,
  formatCedis,
  getOrderStatusMeta,
  getSpiceTileAccent,
  resolveDishImage,
} from "./hospitality.ts";

describe("hospitality utilities", () => {
  it("formats Ghana Cedis amounts consistently", () => {
    assert.equal(formatCedis(185), "GH₵ 185.00");
    assert.equal(formatCedis("1250.5"), "GH₵ 1,250.50");
    assert.equal(formatCedis(null), "GH₵ 0.00");
  });

  it("resolves order status metadata with semantic progress steps", () => {
    const preparing = getOrderStatusMeta("preparing");
    assert.equal(preparing.label, "Preparing");
    assert.equal(preparing.stepIndex, 2);
    assert.equal(preparing.isTerminal, false);

    const cancelled = getOrderStatusMeta("cancelled");
    assert.equal(cancelled.isTerminal, true);
    assert.equal(cancelled.stepIndex, -1);

    const unknown = getOrderStatusMeta("awaiting_courier");
    assert.equal(unknown.label, "Awaiting Courier");
  });

  it("computes bag subtotal, delivery fee, and grand total safely", () => {
    const summary = calculateBagSummary(
      [
        { price: 135, quantity: 2 },
        { price: 35.5, quantity: 1 },
        { price: 99, quantity: -2 },
      ],
      15,
    );
    assert.equal(summary.itemCount, 3);
    assert.equal(summary.subtotal, 305.5);
    assert.equal(summary.deliveryFee, 15);
    assert.equal(summary.total, 320.5);
  });

  it("resolves dish imagery and spice tile accents reliably", () => {
    assert.equal(resolveDishImage("/images/custom.jpg", 2, "jollof"), "/images/custom.jpg");
    assert.equal(resolveDishImage(null, 3, "grilled-tilapia-banku"), "/images/dish-tilapia-banku.jpg");
    assert.equal(resolveDishImage(undefined, 5, "spiced-sobolo"), "/images/drink-sobolo-grill.jpg");
    assert.equal(getSpiceTileAccent(0), getSpiceTileAccent(6));
  });
});
