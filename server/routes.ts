import crypto from "node:crypto";
import { Router, type Request, type Response } from "express";
import { db, type OrderRecord, type ReservationRecord, type CateringRequestRecord } from "./store";
import { presentCateringRequest, presentReservation } from "./presenters";

export const apiRouter = Router();

function extractToken(req: Request): string | null {
  const auth = req.headers.authorization;
  if (auth?.startsWith("Bearer ")) return auth.slice(7).trim();
  return null;
}

function getStaffUser(req: Request) {
  const token = extractToken(req);
  if (!token) return null;
  const session = db.tokens.get(token);
  if (!session || session.kind !== "staff") return null;
  return db.staffUsers.find((u) => u.id === session.userId) ?? null;
}

function getCustomerUser(req: Request) {
  const token = extractToken(req);
  if (!token) return null;
  const session = db.tokens.get(token);
  if (!session || session.kind !== "customer") return null;
  return db.customers.find((c) => c.id === session.userId) ?? null;
}

function requireStaff(req: Request, res: Response) {
  const user = getStaffUser(req);
  if (!user) {
    res.status(401).json({ success: false, message: "Unauthenticated." });
    return null;
  }
  return user;
}

function requireCustomer(req: Request, res: Response) {
  const customer = getCustomerUser(req);
  if (!customer) {
    res.status(401).json({ success: false, message: "Customer authentication required." });
    return null;
  }
  return customer;
}

// ── Health & Public Content ───────────────────────────────────────────────────

apiRouter.get("/health", (_req, res) => {
  res.json({
    success: true,
    message: "Special Delicacies API is running.",
    application: "Special Delicacies",
    version: "1.0.0",
  });
});

apiRouter.get("/public/content", (_req, res) => {
  const published = db.galleryItems.filter((item) => item.is_published !== false);
  const heroItems = published.filter((item) => item.show_in_hero && item.hero_active !== false);
  res.json({
    success: true,
    data: {
      ...db.settings,
      gallery_items: published,
      hero_items: heroItems,
    },
  });
});

apiRouter.get("/menu", (_req, res) => {
  const categories = db.menuCategories
    .filter((cat) => cat.is_active)
    .sort((a, b) => a.display_order - b.display_order)
    .map((cat) => ({
      ...cat,
      available_items: db.menuItems.filter((item) => item.menu_category_id === cat.id && item.is_available),
    }));
  res.json({ success: true, data: categories });
});

apiRouter.get("/delivery-zones", (_req, res) => {
  res.json({ success: true, data: db.deliveryZones.filter((z) => z.is_active) });
});

apiRouter.get("/payment-options", (_req, res) => {
  res.json({
    success: true,
    data: {
      gateways: db.paymentGateways.filter((g) => g.is_enabled),
      methods: [
        { id: "pay_on_delivery", label: "Pay on Delivery / At Table" },
        { id: "online", label: "Online (Card / Mobile Money)" },
      ],
    },
  });
});

apiRouter.post("/contact", (req, res) => {
  const { name, email, phone, subject, message } = req.body ?? {};
  if (!name || !email || !message) {
    return res.status(422).json({ success: false, message: "Name, email, and message are required." });
  }
  const entry = {
    id: db.contactMessages.length + 1,
    name: String(name),
    email: String(email),
    phone: phone ? String(phone) : undefined,
    subject: subject ? String(subject) : "General Enquiry",
    message: String(message),
    created_at: new Date().toISOString(),
  };
  db.contactMessages.push(entry);
  return res.status(201).json({
    success: true,
    message: "Thank you for contacting Special Delicacies. Our team will respond shortly.",
    data: entry,
  });
});

// ── Table QR & Orders ─────────────────────────────────────────────────────────

apiRouter.get("/table-lookup/:token", (req, res) => {
  const table = db.tables.find((t) => t.qr_token === req.params.token || t.table_number.toLowerCase() === req.params.token.toLowerCase());
  if (!table) {
    return res.status(404).json({ success: false, message: "Table QR code not recognised." });
  }
  return res.json({ success: true, data: table });
});

apiRouter.post("/orders", (req, res) => {
  const body = req.body ?? {};
  const rawItems: Array<{ menu_item_id: number; quantity: number }> = Array.isArray(body.items) ? body.items : [];
  if (rawItems.length === 0) {
    return res.status(422).json({ success: false, message: "Select at least one menu item." });
  }

  const lineItems = rawItems
    .map((entry, idx) => {
      const menuItem = db.menuItems.find((m) => m.id === Number(entry.menu_item_id));
      if (!menuItem) return null;
      const qty = Math.max(1, Number(entry.quantity) || 1);
      return {
        id: Date.now() + idx,
        menu_item_id: menuItem.id,
        name: menuItem.name,
        quantity: qty,
        unit_price: menuItem.price,
        line_total: Number((menuItem.price * qty).toFixed(2)),
      };
    })
    .filter((i): i is NonNullable<typeof i> => i !== null);

  if (lineItems.length === 0) {
    return res.status(422).json({ success: false, message: "No valid menu items were provided." });
  }

  const orderType = body.order_type === "dine_in" || body.order_type === "takeaway" ? body.order_type : "delivery";
  const zone = body.delivery_zone_id ? db.deliveryZones.find((z) => z.id === Number(body.delivery_zone_id)) : null;
  const deliveryFee = orderType === "delivery" ? Number(zone?.delivery_fee ?? 20) : 0;
  const subtotal = Number(lineItems.reduce((sum, i) => sum + i.line_total, 0).toFixed(2));
  const totalAmount = Number((subtotal + deliveryFee).toFixed(2));
  const customer = getCustomerUser(req);

  const order: OrderRecord = {
    id: db.orders.length + 1,
    order_number: `SD-${new Date().toISOString().slice(0, 10).replace(/-/g, "")}-${100 + db.orders.length + 1}`,
    order_type: orderType,
    status: "pending",
    payment_status: body.payment_method === "online" ? "paid" : "pending",
    payment_method: String(body.payment_method || "pay_on_delivery"),
    customer_id: customer?.id ?? null,
    customer_name: String(body.customer_name || customer?.name || "Guest"),
    customer_phone: String(body.customer_phone || customer?.phone || ""),
    customer_email: body.customer_email ? String(body.customer_email) : customer?.email ?? null,
    table_number: body.table_number ? String(body.table_number) : null,
    delivery_zone_id: zone?.id ?? null,
    delivery_zone_name: zone?.name ?? null,
    delivery_address: body.delivery_address ? String(body.delivery_address) : null,
    delivery_fee: deliveryFee,
    subtotal,
    total_amount: totalAmount,
    notes: body.notes ? String(body.notes) : null,
    items: lineItems,
    created_at: new Date().toISOString(),
    updated_at: new Date().toISOString(),
  };

  db.orders.unshift(order);
  return res.status(201).json({
    success: true,
    message: "Order placed successfully.",
    data: { order, reference: order.order_number },
  });
});

apiRouter.get("/orders/track/:orderNumber", (req, res) => {
  const order = db.orders.find((o) => o.order_number.toLowerCase() === req.params.orderNumber.toLowerCase());
  if (!order) {
    return res.status(404).json({ success: false, message: "Order number not found." });
  }
  const steps = [
    { key: "placed", label: "Order placed", at: order.created_at },
    ...(order.status !== "pending" && order.status !== "cancelled" ? [{ key: "confirmed", label: "Confirmed by team", at: order.updated_at }] : []),
    ...(["preparing", "ready", "out_for_delivery", "delivered", "completed"].includes(order.status)
      ? [{ key: "preparing", label: "Preparing in kitchen", at: order.updated_at }]
      : []),
    ...(["ready", "out_for_delivery", "delivered", "completed"].includes(order.status)
      ? [{ key: "ready", label: "Ready for service / dispatch", at: order.updated_at }]
      : []),
    ...(["out_for_delivery", "delivered", "completed"].includes(order.status) && order.order_type === "delivery"
      ? [{ key: "out_for_delivery", label: "Out for delivery", at: order.updated_at }]
      : []),
    ...(["delivered", "completed"].includes(order.status)
      ? [{ key: "completed", label: "Delivered & completed", at: order.updated_at }]
      : []),
  ];
  return res.json({ success: true, data: { order, timeline: steps } });
});

apiRouter.get("/payments/verify/:reference", (req, res) => {
  const order = db.orders.find((o) => o.order_number === req.params.reference);
  return res.json({
    success: true,
    data: {
      reference: req.params.reference,
      status: "succeeded",
      amount: order ? order.total_amount.toFixed(2) : "0.00",
      currency: "GHS",
      order_number: order?.order_number ?? req.params.reference,
    },
  });
});

// ── Reservations ──────────────────────────────────────────────────────────────

apiRouter.get("/reservations/config", (_req, res) => {
  res.json({
    success: true,
    data: {
      categories: db.reservationCategories,
      seating_areas: db.seatingAreas.filter((s) => s.is_active),
      tables: db.tables,
      operating_hours: db.settings.operating_hours,
    },
  });
});

apiRouter.get("/reservations/availability", (req, res) => {
  const guests = Math.max(1, Number(req.query.party_size) || 2);
  const matchingTables = db.tables.filter((t) => t.capacity >= Math.min(guests, 12));
  res.json({
    success: true,
    data: {
      available: true,
      available_tables: matchingTables,
      seating_areas: db.seatingAreas.filter((s) => s.is_active && s.capacity >= guests),
    },
  });
});

apiRouter.post("/reservations", (req, res) => {
  const body = req.body ?? {};
  const category = db.reservationCategories.find((c) => c.code === body.category_code) ?? db.reservationCategories[0];
  const area = db.seatingAreas.find((s) => s.id === Number(body.seating_area_id)) ?? db.seatingAreas[0];
  const customer = getCustomerUser(req);

  const startsAt = body.starts_at || new Date(Date.now() + 3600_000 * 3).toISOString();
  const endsAt = body.ends_at || new Date(new Date(startsAt).getTime() + 2 * 3600_000).toISOString();

  const record: ReservationRecord = {
    id: db.reservations.length + 1,
    reference: `RES-2026-${4080 + db.reservations.length + 1}`,
    category_code: category.code,
    category_name: category.name,
    customer_id: customer?.id ?? null,
    customer_name: String(body.customer_name || customer?.name || "Guest"),
    customer_email: String(body.customer_email || customer?.email || ""),
    customer_phone: String(body.customer_phone || customer?.phone || ""),
    party_size: Math.max(1, Number(body.party_size) || 2),
    starts_at: startsAt,
    ends_at: endsAt,
    status: category.requires_approval ? "pending" : "confirmed",
    seating_area_name: area.name,
    table_numbers: ["T2"],
    special_requests: body.special_requests ? String(body.special_requests) : null,
    deposit_amount: "0.00",
    created_at: new Date().toISOString(),
  };

  db.reservations.unshift(record);
  return res.status(201).json({ success: true, message: "Reservation submitted.", data: presentReservation(record) });
});

apiRouter.get("/reservations/:reference", (req, res) => {
  const record = db.reservations.find((r) => r.reference.toLowerCase() === req.params.reference.toLowerCase());
  if (!record) return res.status(404).json({ success: false, message: "Reservation not found." });
  return res.json({ success: true, data: presentReservation(record) });
});

apiRouter.post("/reservations/:reference/cancel", (req, res) => {
  const record = db.reservations.find((r) => r.reference.toLowerCase() === req.params.reference.toLowerCase());
  if (!record) return res.status(404).json({ success: false, message: "Reservation not found." });
  record.status = "cancelled";
  return res.json({ success: true, message: "Reservation cancelled.", data: presentReservation(record) });
});

// ── Catering ──────────────────────────────────────────────────────────────────

apiRouter.get("/catering/options", (_req, res) => {
  res.json({
    success: true,
    data: {
      event_types: ["Wedding Reception", "Corporate Summit", "Birthday Celebration", "Private Dinner", "Funeral / Thanksgiving", "School Gala"],
      service_styles: ["Buffet & Chafing Service", "Plated Fine Dining", "Drop-off Executive Trays", "Cocktail Canapés"],
      menu_packages: db.menuItems.slice(0, 6),
    },
  });
});

apiRouter.post("/catering/requests", (req, res) => {
  const body = req.body ?? {};
  const customer = getCustomerUser(req);
  const record: CateringRequestRecord = {
    id: db.cateringRequests.length + 1,
    reference: `CAT-2026-${8810 + db.cateringRequests.length + 1}`,
    customer_id: customer?.id ?? null,
    contact_name: String(body.contact_name || customer?.name || ""),
    contact_email: String(body.contact_email || customer?.email || ""),
    contact_phone: String(body.contact_phone || customer?.phone || ""),
    event_type: String(body.event_type || "Private Celebration"),
    event_date: String(body.event_date || new Date(Date.now() + 7 * 86400_000).toISOString().slice(0, 10)),
    guest_count: Math.max(10, Number(body.guest_count) || 50),
    venue_address: String(body.venue_address || "Accra"),
    service_style: String(body.service_style || "Buffet & Chafing Service"),
    budget_estimate: String(body.budget_estimate || (Math.max(10, Number(body.guest_count) || 50) * 140).toFixed(2)),
    status: "submitted",
    notes: body.notes ? String(body.notes) : null,
    created_at: new Date().toISOString(),
  };
  db.cateringRequests.unshift(record);
  return res.status(201).json({ success: true, message: "Catering enquiry received.", data: record });
});

apiRouter.post("/catering/lookup", (req, res) => {
  const ref = String(req.body?.reference || "").trim().toLowerCase();
  const record = db.cateringRequests.find((c) => c.reference.toLowerCase() === ref);
  if (!record) return res.status(404).json({ success: false, message: "No catering request matched that reference." });
  return res.json({ success: true, data: record });
});

// ── Live Chat ─────────────────────────────────────────────────────────────────

apiRouter.get("/chat/availability", (_req, res) => {
  res.json({ success: true, data: db.chatAvailability });
});

apiRouter.post("/chat/conversations", (req, res) => {
  const { visitor_token, name, email } = req.body ?? {};
  const publicId = `chat_${crypto.randomBytes(6).toString("hex")}`;
  const now = new Date().toISOString();
  const conv = {
    public_id: publicId,
    visitor_channel: `chat.visitor.${publicId}`,
    visitor_token: String(visitor_token || ""),
    visitor_name: String(name || "Guest"),
    visitor_email: String(email || ""),
    status: "open" as const,
    assigned: true,
    updated_at: now,
    messages: [
      {
        id: 1,
        client_message_id: null,
        author_kind: "staff" as const,
        message_type: "text" as const,
        body: `Akwaaba ${name || "there"}! Welcome to Special Delicacies. How can we help with your order, reservation, or catering enquiry today?`,
        deleted: false,
        attachment_name: null,
        attachment_url: null,
        thumbnail_url: null,
        created_at: now,
        sent_at: now,
        delivered_at: now,
        read_at: null,
      },
    ],
  };
  db.chatConversations.unshift(conv);
  return res.status(201).json({
    success: true,
    data: { public_id: conv.public_id, visitor_channel: conv.visitor_channel, status: conv.status, assigned: conv.assigned },
  });
});

apiRouter.get("/chat/conversations/:publicId/messages", (req, res) => {
  const conv = db.chatConversations.find((c) => c.public_id === req.params.publicId);
  if (!conv) return res.status(404).json({ success: false, message: "Conversation not found." });
  return res.json({
    success: true,
    data: {
      conversation: { public_id: conv.public_id, visitor_channel: conv.visitor_channel, status: conv.status, assigned: conv.assigned },
      messages: conv.messages,
    },
  });
});

apiRouter.post("/chat/conversations/:publicId/messages", (req, res) => {
  const conv = db.chatConversations.find((c) => c.public_id === req.params.publicId);
  if (!conv) return res.status(404).json({ success: false, message: "Conversation not found." });
  const bodyText = typeof req.body?.body === "string" ? req.body.body : "(Attachment)";
  const now = new Date().toISOString();
  const msg = {
    id: conv.messages.length + 1,
    client_message_id: req.body?.client_message_id ?? null,
    author_kind: "visitor" as const,
    message_type: "text" as const,
    body: bodyText,
    deleted: false,
    attachment_name: null,
    attachment_url: null,
    thumbnail_url: null,
    created_at: now,
    sent_at: now,
    delivered_at: now,
    read_at: now,
  };
  conv.messages.push(msg);
  conv.updated_at = now;
  return res.status(201).json({ success: true, data: msg });
});

apiRouter.post("/chat/conversations/:publicId/receipts", (_req, res) => {
  res.json({ success: true });
});

apiRouter.post("/chat/conversations/:publicId/typing", (_req, res) => {
  res.json({ success: true });
});

// ── Staff Auth ────────────────────────────────────────────────────────────────

apiRouter.post("/auth/login", (req, res) => {
  const { email, password } = req.body ?? {};
  const user = db.staffUsers.find((u) => u.email.toLowerCase() === String(email || "").trim().toLowerCase());
  if (!user) return res.status(422).json({ success: false, message: "No account found with that email address." });
  if (user.password !== String(password || "")) {
    return res.status(422).json({ success: false, message: "Incorrect password. Please try again." });
  }
  if (!user.is_active) {
    return res.status(403).json({ success: false, message: "Your account is deactivated. Contact the Super Admin." });
  }
  const token = `staff_${crypto.randomBytes(24).toString("hex")}`;
  db.tokens.set(token, { kind: "staff", userId: user.id });
  const { password: _pw, ...safeUser } = user;
  return res.json({ success: true, message: "Authenticated successfully.", data: { token, user: safeUser } });
});

apiRouter.get("/auth/me", (req, res) => {
  const user = requireStaff(req, res);
  if (!user) return;
  const { password: _pw, ...safeUser } = user;
  return res.json({ success: true, data: safeUser });
});

apiRouter.patch("/auth/profile", (req, res) => {
  const user = requireStaff(req, res);
  if (!user) return;
  if (req.body?.name) user.name = String(req.body.name);
  if (req.body?.phone !== undefined) user.phone = String(req.body.phone);
  const { password: _pw, ...safeUser } = user;
  return res.json({ success: true, message: "Profile updated successfully.", data: safeUser });
});

apiRouter.post("/auth/logout", (req, res) => {
  const token = extractToken(req);
  if (token) db.tokens.delete(token);
  res.json({ success: true, message: "Logged out successfully." });
});

// ── Customer Auth & Portal ────────────────────────────────────────────────────

apiRouter.post("/customers/login", (req, res) => {
  const { identifier, email, password } = req.body ?? {};
  const loginId = String(identifier || email || "").trim().toLowerCase();
  const customer = db.customers.find(
    (c) => (c.email && c.email.toLowerCase() === loginId) || c.phone.toLowerCase() === loginId,
  );
  if (!customer || customer.password !== String(password || "")) {
    return res.status(422).json({ success: false, message: "Invalid customer credentials." });
  }
  const token = `cust_${crypto.randomBytes(24).toString("hex")}`;
  db.tokens.set(token, { kind: "customer", userId: customer.id });
  const { password: _pw, ...safe } = customer;
  return res.json({ success: true, message: "Signed in.", data: { token, customer: safe } });
});

apiRouter.post("/customers/register", (req, res) => {
  const { name, email, phone, password } = req.body ?? {};
  if (!name || !phone || !password) {
    return res.status(422).json({ success: false, message: "Name, phone number, and password are required." });
  }
  const id = db.customers.length + 1;
  const now = new Date().toISOString();
  const customer = {
    id,
    reference: `CUST-${String(id).padStart(4, "0")}`,
    name: String(name),
    email: email ? String(email) : null,
    phone: String(phone),
    password: String(password),
    customer_type: "individual" as const,
    status: "active" as const,
    email_verified: true,
    phone_verified: true,
    email_verified_at: now,
    phone_verified_at: now,
    joined_at: now,
    last_activity_at: now,
    categories: ["individual"],
    loyalty_points: 100,
    credit_balance: 0,
  };
  db.customers.push(customer);
  const token = `cust_${crypto.randomBytes(24).toString("hex")}`;
  db.tokens.set(token, { kind: "customer", userId: customer.id });
  const { password: _pw, ...safe } = customer;
  return res.status(201).json({ success: true, message: "Account created.", data: { token, customer: safe } });
});

apiRouter.get("/customer/profile", (req, res) => {
  const c = requireCustomer(req, res);
  if (!c) return;
  const { password: _pw, ...safe } = c;
  return res.json({ success: true, data: safe });
});

apiRouter.patch("/customer/profile", (req, res) => {
  const c = requireCustomer(req, res);
  if (!c) return;
  if (req.body?.name) c.name = String(req.body.name);
  if (req.body?.email !== undefined) c.email = req.body.email ? String(req.body.email) : null;
  if (req.body?.phone) c.phone = String(req.body.phone);
  const { password: _pw, ...safe } = c;
  return res.json({ success: true, message: "Profile updated.", data: safe });
});

apiRouter.post("/customer/logout", (req, res) => {
  const token = extractToken(req);
  if (token) db.tokens.delete(token);
  res.json({ success: true });
});

apiRouter.get("/customer/orders", (req, res) => {
  const c = requireCustomer(req, res);
  if (!c) return;
  res.json({ success: true, data: db.orders.filter((o) => o.customer_id === c.id || o.customer_email === c.email) });
});

apiRouter.get("/customer/reservations", (req, res) => {
  const c = requireCustomer(req, res);
  if (!c) return;
  const rows = db.reservations
    .filter((r) => r.customer_id === c.id || r.customer_email === c.email)
    .map(presentReservation);
  res.json({ success: true, data: rows, meta: { current_page: 1, last_page: 1, total: rows.length } });
});

apiRouter.get("/customer/reservations/:reference", (req, res) => {
  const c = requireCustomer(req, res);
  if (!c) return;
  const record = db.reservations.find((r) => r.reference === req.params.reference);
  if (!record) return res.status(404).json({ success: false, message: "Reservation not found." });
  return res.json({ success: true, data: presentReservation(record) });
});

apiRouter.get("/customer/portals", (req, res) => {
  const c = requireCustomer(req, res);
  if (!c) return;
  const categories = c.categories ?? [];
  res.json({
    success: true,
    data: { corporate: categories.includes("corporate"), school: categories.includes("school") },
  });
});

apiRouter.get("/customer/addresses", (req, res) => {
  const c = requireCustomer(req, res);
  if (!c) return;
  res.json({ success: true, data: db.customerAddresses.filter((a) => a.customer_id === c.id) });
});

apiRouter.post("/customer/addresses", (req, res) => {
  const c = requireCustomer(req, res);
  if (!c) return;
  const zone = db.deliveryZones.find((z) => z.id === Number(req.body?.delivery_zone_id)) ?? db.deliveryZones[0];
  const next = {
    id: db.customerAddresses.length + 1,
    customer_id: c.id,
    label: String(req.body?.label || "Saved Address"),
    delivery_zone_id: zone.id,
    zone_name: zone.name,
    address_line: String(req.body?.address_line || ""),
    instructions: String(req.body?.instructions || ""),
    is_default: db.customerAddresses.filter((a) => a.customer_id === c.id).length === 0,
  };
  db.customerAddresses.push(next);
  res.status(201).json({ success: true, data: next });
});

apiRouter.delete("/customer/addresses/:id", (req, res) => {
  const c = requireCustomer(req, res);
  if (!c) return;
  const idx = db.customerAddresses.findIndex((a) => a.id === Number(req.params.id) && a.customer_id === c.id);
  if (idx >= 0) db.customerAddresses.splice(idx, 1);
  res.json({ success: true });
});

apiRouter.get("/customer/notifications", (req, res) => {
  const c = requireCustomer(req, res);
  if (!c) return;
  const items = db.customerNotifications.filter((n) => n.customer_id === c.id);
  res.json({
    success: true,
    data: {
      items,
      unread_count: items.filter((n) => !n.read_at).length,
    },
  });
});

apiRouter.post("/customer/notifications/read-all", (req, res) => {
  const c = requireCustomer(req, res);
  if (!c) return;
  const now = new Date().toISOString();
  db.customerNotifications.filter((n) => n.customer_id === c.id).forEach((n) => { n.read_at = now; });
  res.json({ success: true });
});

apiRouter.get("/customer/loyalty", (req, res) => {
  const c = requireCustomer(req, res);
  if (!c) return;
  res.json({
    success: true,
    data: {
      points_balance: c.loyalty_points,
      tier: c.loyalty_points >= 1000 ? "Gold" : "Silver",
      currency: "GHS",
      redeemable_value: (c.loyalty_points * 0.05).toFixed(2),
    },
  });
});

apiRouter.get("/customer/loyalty/history", (req, res) => {
  const c = requireCustomer(req, res);
  if (!c) return;
  res.json({
    success: true,
    data: [
      { id: 1, type: "earned", points: 250, description: "Order SD-20261201-101", created_at: new Date(Date.now() - 2 * 86400_000).toISOString() },
      { id: 2, type: "earned", points: 1200, description: "Welcome & VIP Dining Bonus", created_at: new Date(Date.now() - 15 * 86400_000).toISOString() },
    ],
  });
});

apiRouter.get("/customer/feedback", (req, res) => {
  const c = requireCustomer(req, res);
  if (!c) return;
  res.json({ success: true, data: db.customerFeedback.filter((f) => f.customer_id === c.id) });
});

apiRouter.post("/customer/feedback", (req, res) => {
  const c = requireCustomer(req, res);
  if (!c) return;
  const entry = {
    id: db.customerFeedback.length + 1,
    customer_id: c.id,
    rating: Math.max(1, Math.min(5, Number(req.body?.rating) || 5)),
    category: String(req.body?.category || "Dining Experience"),
    comment: String(req.body?.comment || ""),
    status: "submitted",
    created_at: new Date().toISOString(),
  };
  db.customerFeedback.unshift(entry);
  res.status(201).json({ success: true, data: entry });
});

apiRouter.get("/customer/marketing-consent", (_req, res) => {
  res.json({ success: true, data: { email_opt_in: true, sms_opt_in: true, updated_at: new Date().toISOString() } });
});

apiRouter.patch("/customer/marketing-consent", (req, res) => {
  res.json({
    success: true,
    data: { email_opt_in: Boolean(req.body?.email_opt_in), sms_opt_in: Boolean(req.body?.sms_opt_in), updated_at: new Date().toISOString() },
  });
});

apiRouter.get("/customer/credit", (req, res) => {
  const c = requireCustomer(req, res);
  if (!c) return;
  res.json({
    success: true,
    data: {
      accounts: [
        {
          payer: { type: "customer", id: c.id, name: c.name },
          balances: [{ currency: "GHS", available_balance: c.credit_balance.toFixed(2) }],
          history: [
            { type: "designation", amount: c.credit_balance.toFixed(2), currency: "GHS", reason: "Advance dining deposit", source_reference: "DEP-2026-001", invoice_number: null, actor: "Restaurant Super Admin", created_at: new Date(Date.now() - 10 * 86400_000).toISOString() },
          ],
        },
      ],
    },
  });
});

apiRouter.get("/customer/deposits/options", (req, res) => {
  const c = requireCustomer(req, res);
  if (!c) return;
  res.json({
    success: true,
    data: {
      payers: [{ type: "customer", id: c.id, name: c.name }],
      gateways: db.paymentGateways.filter((g) => g.is_enabled).map((g) => ({ id: g.id, provider: g.provider, name: g.display_name })),
      intents: ["deposit", "advance"],
      currency: "GHS",
    },
  });
});

apiRouter.get("/customer/deposits", (_req, res) => {
  res.json({ success: true, data: [] });
});

apiRouter.get("/customer/catering", (req, res) => {
  const c = requireCustomer(req, res);
  if (!c) return;
  const rows = db.cateringRequests
    .filter((r) => r.customer_id === c.id || r.contact_email === c.email)
    .map(presentCateringRequest);
  res.json({ success: true, data: rows, meta: { current_page: 1, last_page: 1, total: rows.length } });
});

apiRouter.get("/customer/catering/:reference", (req, res) => {
  const c = requireCustomer(req, res);
  if (!c) return;
  const record = db.cateringRequests.find(
    (r) => r.reference === req.params.reference && (r.customer_id === c.id || r.contact_email === c.email),
  );
  if (!record) return res.status(404).json({ success: false, message: "Catering request not found." });
  return res.json({ success: true, data: presentCateringRequest(record) });
});

apiRouter.get("/customer/documents", (_req, res) => {
  res.json({ success: true, data: [] });
});

apiRouter.get("/customer/payments", (_req, res) => {
  res.json({ success: true, data: [] });
});

apiRouter.get("/customer/organisations", (_req, res) => {
  res.json({
    success: true,
    data: [
      { id: 1, name: "Gold Coast Ventures Ltd", type: "corporate", role: "coordinator", status: "active" },
      { id: 2, name: "Ridge International Academy", type: "school", role: "bursar", status: "active" },
    ],
  });
});

// ── Admin APIs ────────────────────────────────────────────────────────────────

apiRouter.get("/admin/dashboard/stats", (req, res) => {
  if (!requireStaff(req, res)) return;
  const totalRevenue = db.orders.reduce((sum, o) => sum + (o.status !== "cancelled" ? o.total_amount : 0), 0);
  res.json({
    success: true,
    data: {
      orders_today: db.orders.length,
      active_orders: db.orders.filter((o) => !["completed", "cancelled", "delivered"].includes(o.status)).length,
      revenue_today: totalRevenue.toFixed(2),
      currency: "GHS",
      reservations_upcoming: db.reservations.filter((r) => r.status !== "cancelled").length,
      catering_open: db.cateringRequests.filter((c) => !["completed", "declined"].includes(c.status)).length,
      menu_items_count: db.menuItems.length,
      recent_orders: db.orders.slice(0, 6),
    },
  });
});

apiRouter.get("/admin/orders", (req, res) => {
  if (!requireStaff(req, res)) return;
  res.json({ success: true, data: db.orders });
});

apiRouter.patch("/admin/orders/:id/status", (req, res) => {
  if (!requireStaff(req, res)) return;
  const order = db.orders.find((o) => o.id === Number(req.params.id));
  if (!order) return res.status(404).json({ success: false, message: "Order not found." });
  if (req.body?.status) {
    order.status = req.body.status;
    order.updated_at = new Date().toISOString();
  }
  return res.json({ success: true, data: order });
});

apiRouter.get("/admin/menu/overview", (req, res) => {
  if (!requireStaff(req, res)) return;
  res.json({
    success: true,
    data: {
      categories_count: db.menuCategories.length,
      items_count: db.menuItems.length,
      available_count: db.menuItems.filter((i) => i.is_available).length,
      categories: db.menuCategories,
      items: db.menuItems,
    },
  });
});

apiRouter.get("/admin/menu/categories", (req, res) => {
  if (!requireStaff(req, res)) return;
  res.json({ success: true, data: db.menuCategories });
});

apiRouter.post("/admin/menu/categories", (req, res) => {
  if (!requireStaff(req, res)) return;
  const cat = {
    id: db.menuCategories.length + 1,
    name: String(req.body?.name || "New Category"),
    slug: String(req.body?.name || "new-category").toLowerCase().replace(/[^a-z0-9]+/g, "-"),
    description: String(req.body?.description || ""),
    display_order: db.menuCategories.length + 1,
    is_active: true,
  };
  db.menuCategories.push(cat);
  res.status(201).json({ success: true, data: cat });
});

apiRouter.patch("/admin/menu/categories/:id/status", (req, res) => {
  if (!requireStaff(req, res)) return;
  const cat = db.menuCategories.find((c) => c.id === Number(req.params.id));
  if (!cat) return res.status(404).json({ success: false, message: "Category not found." });
  cat.is_active = Boolean(req.body?.is_active ?? !cat.is_active);
  return res.json({ success: true, data: cat });
});

apiRouter.get("/admin/menu/items", (req, res) => {
  if (!requireStaff(req, res)) return;
  res.json({ success: true, data: db.menuItems });
});

apiRouter.post("/admin/menu/items", (req, res) => {
  if (!requireStaff(req, res)) return;
  const item = {
    id: db.menuItems.length + 1,
    menu_category_id: Number(req.body?.menu_category_id) || 1,
    name: String(req.body?.name || "New Dish"),
    slug: String(req.body?.name || "new-dish").toLowerCase().replace(/[^a-z0-9]+/g, "-"),
    description: String(req.body?.description || ""),
    price: Number(req.body?.price) || 0,
    image_url: String(req.body?.image_url || "/images/hero-jollof.jpg"),
    is_available: req.body?.is_available !== false,
    is_featured: Boolean(req.body?.is_featured),
    dietary_tags: [],
    preparation_time_minutes: 15,
  };
  db.menuItems.push(item);
  res.status(201).json({ success: true, data: item });
});

apiRouter.patch("/admin/menu/items/:id/availability", (req, res) => {
  if (!requireStaff(req, res)) return;
  const item = db.menuItems.find((i) => i.id === Number(req.params.id));
  if (!item) return res.status(404).json({ success: false, message: "Item not found." });
  item.is_available = Boolean(req.body?.is_available ?? !item.is_available);
  return res.json({ success: true, data: item });
});

apiRouter.get("/admin/tables", (req, res) => {
  if (!requireStaff(req, res)) return;
  res.json({ success: true, data: db.tables });
});

apiRouter.post("/admin/tables", (req, res) => {
  if (!requireStaff(req, res)) return;
  const area = db.seatingAreas.find((s) => s.id === Number(req.body?.seating_area_id)) ?? db.seatingAreas[0];
  const tbl = {
    id: db.tables.length + 1,
    table_number: String(req.body?.table_number || `T${db.tables.length + 1}`),
    capacity: Number(req.body?.capacity) || 4,
    seating_area_id: area.id,
    seating_area_name: area.name,
    status: "available",
    qr_token: `tbl-${crypto.randomBytes(4).toString("hex")}`,
  };
  db.tables.push(tbl);
  res.status(201).json({ success: true, data: tbl });
});

apiRouter.get("/admin/seating-areas", (req, res) => {
  if (!requireStaff(req, res)) return;
  res.json({ success: true, data: db.seatingAreas });
});

apiRouter.get("/admin/reservations", (req, res) => {
  if (!requireStaff(req, res)) return;
  res.json({ success: true, data: db.reservations.map(presentReservation) });
});

apiRouter.patch("/admin/reservations/:id/status", (req, res) => {
  if (!requireStaff(req, res)) return;
  const r = db.reservations.find((item) => item.id === Number(req.params.id));
  if (!r) return res.status(404).json({ success: false, message: "Reservation not found." });
  if (req.body?.status) r.status = req.body.status;
  return res.json({ success: true, data: presentReservation(r) });
});

apiRouter.get("/admin/delivery-zones", (req, res) => {
  if (!requireStaff(req, res)) return;
  res.json({ success: true, data: db.deliveryZones });
});

apiRouter.post("/admin/delivery-zones", (req, res) => {
  if (!requireStaff(req, res)) return;
  const zone = {
    id: db.deliveryZones.length + 1,
    name: String(req.body?.name || "New Zone"),
    description: String(req.body?.description || ""),
    delivery_fee: Number(req.body?.delivery_fee) || 20,
    is_active: true,
  };
  db.deliveryZones.push(zone);
  res.status(201).json({ success: true, data: zone });
});

apiRouter.get("/admin/customers", (req, res) => {
  if (!requireStaff(req, res)) return;
  const q = String(req.query.search || "").trim().toLowerCase();
  const rows = db.customers.filter(
    (c) => !q || c.name.toLowerCase().includes(q) || (c.email ?? "").toLowerCase().includes(q) || c.phone.includes(q),
  );
  res.json({ success: true, data: { data: rows, meta: { current_page: 1, last_page: 1, total: rows.length } } });
});

apiRouter.post("/admin/customers", (req, res) => {
  if (!requireStaff(req, res)) return;
  const id = db.customers.length + 1;
  const customer = {
    id,
    reference: `CUST-${String(id).padStart(4, "0")}`,
    name: String(req.body?.name || "New Customer"),
    email: req.body?.email ? String(req.body.email) : null,
    phone: String(req.body?.phone || ""),
    password: "password",
    customer_type: "individual" as const,
    status: "active" as const,
    email_verified: false,
    phone_verified: false,
    email_verified_at: null,
    phone_verified_at: null,
    joined_at: new Date().toISOString(),
    last_activity_at: new Date().toISOString(),
    categories: ["individual"],
    loyalty_points: 0,
    credit_balance: 0,
  };
  db.customers.push(customer);
  res.status(201).json({ success: true, data: { ...customer, memberships: [] } });
});

apiRouter.get("/admin/customers/:id", (req, res) => {
  if (!requireStaff(req, res)) return;
  const customer = db.customers.find((c) => c.id === Number(req.params.id));
  if (!customer) return res.status(404).json({ success: false, message: "Customer not found." });
  return res.json({
    success: true,
    data: {
      customer: { ...customer, memberships: [] },
      activity: [{ action: "customer.registered", occurred_at: customer.joined_at, actor: null, fields: [] }],
    },
  });
});

apiRouter.put("/admin/customers/:id", (req, res) => {
  if (!requireStaff(req, res)) return;
  const customer = db.customers.find((c) => c.id === Number(req.params.id));
  if (!customer) return res.status(404).json({ success: false, message: "Customer not found." });
  if (req.body?.name) customer.name = String(req.body.name);
  if (req.body?.email !== undefined) customer.email = req.body.email ? String(req.body.email) : null;
  if (req.body?.phone) customer.phone = String(req.body.phone);
  return res.json({ success: true, data: { ...customer, memberships: [] } });
});

apiRouter.get("/admin/customers/:id/financials", (req, res) => {
  if (!requireStaff(req, res)) return;
  const customer = db.customers.find((c) => c.id === Number(req.params.id));
  if (!customer) return res.status(404).json({ success: false, message: "Customer not found." });
  return res.json({
    success: true,
    data: {
      currency: "GHS",
      payments_received: "285.00",
      payments_count: 1,
      deposits_total: customer.credit_balance.toFixed(2),
      deposits_count: customer.credit_balance > 0 ? 1 : 0,
      outstanding_invoices: "0.00",
      outstanding_invoice_count: 0,
      credit_balance: customer.credit_balance.toFixed(2),
      refunds_total: "0.00",
      refunds_confirmed_count: 0,
      refunds_pending_count: 0,
      last_payment_at: new Date().toISOString(),
    },
  });
});

apiRouter.get("/admin/crm/categories", (req, res) => {
  if (!requireStaff(req, res)) return;
  res.json({ success: true, data: db.crmCategories });
});

apiRouter.get("/admin/crm/segments", (req, res) => {
  if (!requireStaff(req, res)) return;
  res.json({
    success: true,
    data: [
      { key: "all", label: "All Customers", count: db.customers.length },
      { key: "vip", label: "VIP Diners", count: db.customers.filter((c) => c.categories.includes("vip")).length },
      { key: "corporate", label: "Corporate", count: db.customers.filter((c) => c.categories.includes("corporate")).length },
    ],
  });
});

apiRouter.get("/admin/crm/customers", (req, res) => {
  if (!requireStaff(req, res)) return;
  res.json({
    success: true,
    data: {
      data: db.customers.map((c) => ({
        ...c,
        categories: db.crmCategories.filter((cat) => c.categories.includes(cat.slug)),
        loyalty: { points_balance: c.loyalty_points, lifetime_earned: c.loyalty_points, lifetime_redeemed: 0 },
        activity_counts: { orders: 1, catering_requests: 0, reservations: 1, feedback: 1 },
      })),
      meta: { current_page: 1, last_page: 1, total: db.customers.length },
    },
  });
});

apiRouter.get("/admin/crm/customers/:id", (req, res) => {
  if (!requireStaff(req, res)) return;
  const c = db.customers.find((item) => item.id === Number(req.params.id));
  if (!c) return res.status(404).json({ success: false, message: "Customer not found." });
  return res.json({
    success: true,
    data: {
      customer: {
        ...c,
        categories: db.crmCategories.filter((cat) => c.categories.includes(cat.slug)),
        loyalty: { points_balance: c.loyalty_points, lifetime_earned: c.loyalty_points, lifetime_redeemed: 0 },
        marketing_consent: { email_opt_in: true, sms_opt_in: true },
        activity_counts: { orders: 1, catering_requests: 0, reservations: 1, feedback: 1 },
      },
      notes: db.crmNotes[c.id] ?? [],
      customer_value: { available: false, reason: "Customer lifetime value reporting is disabled until baseline period closes." },
    },
  });
});

apiRouter.post("/admin/crm/customers/:id/notes", (req, res) => {
  const user = requireStaff(req, res);
  if (!user) return;
  const id = Number(req.params.id);
  const notes = (db.crmNotes[id] ??= []);
  notes.unshift({ id: notes.length + 1, body: String(req.body?.body || ""), author_name: user.name, created_at: new Date().toISOString() });
  res.status(201).json({ success: true });
});

apiRouter.get("/admin/crm/customers/:id/history", (req, res) => {
  if (!requireStaff(req, res)) return;
  res.json({ success: true, data: { data: [], meta: { current_page: 1, last_page: 1, total: 0 } } });
});

apiRouter.get("/admin/payment-gateways", (req, res) => {
  if (!requireStaff(req, res)) return;
  res.json({
    success: true,
    data: {
      gateways: db.paymentGateways,
      supported_providers: [
        { provider: "paystack", display_name: "Paystack", fields: ["public_key", "secret_key", "webhook_secret"] },
        { provider: "hubtel", display_name: "Hubtel", fields: ["public_key", "secret_key", "collection_account_number"] },
        { provider: "korapay", display_name: "Korapay", fields: ["public_key", "secret_key"] },
      ],
    },
  });
});

apiRouter.get("/admin/settings", (req, res) => {
  if (!requireStaff(req, res)) return;
  res.json({ success: true, data: db.settings });
});

apiRouter.put("/admin/settings", (req, res) => {
  if (!requireStaff(req, res)) return;
  Object.assign(db.settings, req.body ?? {});
  res.json({ success: true, message: "Settings updated.", data: db.settings });
});

apiRouter.get("/admin/staff", (req, res) => {
  if (!requireStaff(req, res)) return;
  res.json({
    success: true,
    data: db.staffUsers.map(({ password: _pw, ...u }) => u),
  });
});

apiRouter.get("/admin/catering/requests", (req, res) => {
  if (!requireStaff(req, res)) return;
  res.json({ success: true, data: db.cateringRequests });
});

apiRouter.get("/admin/chat/conversations", (req, res) => {
  if (!requireStaff(req, res)) return;
  res.json({ success: true, data: db.chatConversations });
});

apiRouter.post("/admin/chat/conversations/:publicId/messages", (req, res) => {
  if (!requireStaff(req, res)) return;
  const conv = db.chatConversations.find((c) => c.public_id === req.params.publicId);
  if (!conv) return res.status(404).json({ success: false, message: "Conversation not found." });
  const now = new Date().toISOString();
  const msg = {
    id: conv.messages.length + 1,
    client_message_id: null,
    author_kind: "staff" as const,
    message_type: "text" as const,
    body: String(req.body?.body || ""),
    deleted: false,
    attachment_name: null,
    attachment_url: null,
    thumbnail_url: null,
    created_at: now,
    sent_at: now,
    delivered_at: now,
    read_at: null,
  };
  conv.messages.push(msg);
  conv.updated_at = now;
  return res.status(201).json({ success: true, data: msg });
});

apiRouter.get("/admin/financials/snapshot", (req, res) => {
  if (!requireStaff(req, res)) return;
  const paid = db.orders.filter((o) => o.payment_status === "paid").reduce((s, o) => s + o.total_amount, 0);
  const pending = db.orders.filter((o) => o.payment_status === "pending").reduce((s, o) => s + o.total_amount, 0);
  res.json({
    success: true,
    data: {
      currency: "GHS",
      verified_receipts: paid.toFixed(2),
      pending_collections: pending.toFixed(2),
      customer_credits: db.customers.reduce((s, c) => s + c.credit_balance, 0).toFixed(2),
      refunds_pending: "0.00",
    },
  });
});

apiRouter.get("/admin/reports/overview", (req, res) => {
  if (!requireStaff(req, res)) return;
  const preset = String(req.query.preset || "this_month");
  const totalSales = db.orders.reduce((s, o) => s + o.total_amount, 0);
  res.json({
    success: true,
    data: {
      period: {
        preset,
        label: preset.replace(/_/g, " "),
        from: new Date(Date.now() - 30 * 86400_000).toISOString().slice(0, 10),
        to: new Date().toISOString().slice(0, 10),
        timezone: "Africa/Accra",
        previous: { label: "Previous period", from: "", to: "" },
      },
      commercial_visible: true,
      financial_visible: true,
      metrics: [
        { key: "catering_requests", label: "Catering requests", definition: "Enquiries received in period", format: "number", value: db.cateringRequests.length, previous: 1, change: 0 },
        { key: "quotations_awaiting_response", label: "Quotations awaiting response", definition: "Issued quotes pending approval", format: "number", value: 1, previous: 1, change: 0 },
        { key: "scheduled_meal_quantity", label: "Scheduled meals", definition: "Contracted corporate & school portions", format: "number", value: 120, previous: 100, change: 20 },
        { key: "production_incomplete", label: "Active production jobs", definition: "Kitchen & dispatch jobs in progress", format: "number", value: db.orders.filter((o) => o.status !== "completed").length, previous: 2, change: 0 },
        { key: "deliveries_scheduled", label: "Deliveries scheduled", definition: "Active delivery dispatches", format: "number", value: db.orders.filter((o) => o.order_type === "delivery").length, previous: 1, change: 0 },
        { key: "reservations", label: "Reservations", definition: "Booked table & venue reservations", format: "number", value: db.reservations.length, previous: 1, change: 0 },
        { key: "open_exceptions", label: "Open exceptions", definition: "Items requiring manager review", format: "number", value: 0, previous: 0, change: 0 },
        { key: "verified_receipts", label: "Verified receipts", definition: "Settled order & deposit receipts", format: "money", value: [{ currency: "GHS", amount: totalSales.toFixed(2) }], previous: [{ currency: "GHS", amount: "210.00" }], change: null },
      ],
      notes: ["All figures reflect live records in the active workspace."],
    },
  });
});

apiRouter.get("/admin/reports/exceptions", (req, res) => {
  if (!requireStaff(req, res)) return;
  res.json({
    success: true,
    data: {
      period: { preset: "today", label: "Today", from: "", to: "", timezone: "Africa/Accra", previous: { label: "", from: "", to: "" } },
      summary: { open_exceptions: 0, groups_with_exceptions: 0, groups_visible: 3 },
      groups: [
        { key: "catering", label: "Unquoted catering requests", definition: "Enquiries waiting over 24 hours for a quotation", count: 0, link: "/admin/catering", financial: false },
        { key: "orders", label: "Delayed kitchen orders", definition: "Confirmed orders waiting longer than target prep time", count: 0, link: "/admin/kitchen", financial: false },
        { key: "payments", label: "Unverified online payments", definition: "Gateway transactions pending callback confirmation", count: 0, link: "/admin/financials", financial: true },
      ],
    },
  });
});

apiRouter.post("/customer/verification/:channel/request", (req, res) => {
  if (!requireCustomer(req, res)) return;
  res.json({ success: true, data: { challenge_id: `chk_${crypto.randomBytes(4).toString("hex")}` } });
});

apiRouter.post("/customer/verification/:channel/verify", (req, res) => {
  const c = requireCustomer(req, res);
  if (!c) return;
  if (req.params.channel === "email") c.email_verified_at = new Date().toISOString();
  if (req.params.channel === "phone") c.phone_verified_at = new Date().toISOString();
  res.json({ success: true, message: "Verified." });
});

apiRouter.post("/customer/deposits", (req, res) => {
  const c = requireCustomer(req, res);
  if (!c) return;
  const amount = Number(req.body?.amount || 0);
  c.credit_balance = Number((c.credit_balance + amount).toFixed(2));
  const reference = `DEP-2026-${Math.floor(100 + Math.random() * 900)}`;
  res.status(201).json({
    success: true,
    data: {
      reference,
      amount: amount.toFixed(2),
      currency: "GHS",
      intent: req.body?.intent || "deposit",
      status: "succeeded",
      origin: "online",
      payment_method: "gateway",
      provider: "paystack",
      payer: { type: "customer", id: c.id, name: c.name },
      created_at: new Date().toISOString(),
      verified_at: new Date().toISOString(),
      received_at: new Date().toISOString(),
      checkout_url: null,
      external_reference: `EXT-${reference}`,
      credited: true,
    },
  });
});

apiRouter.post("/auth/verification/:channel/request", (req, res) => {
  if (!requireStaff(req, res)) return;
  res.json({ success: true, data: { challenge_id: `chk_${crypto.randomBytes(4).toString("hex")}` } });
});

apiRouter.post("/auth/verification/:channel/verify", (req, res) => {
  const u = requireStaff(req, res);
  if (!u) return;
  if (req.params.channel === "email") u.email_verified_at = new Date().toISOString();
  if (req.params.channel === "phone") u.phone_verified_at = new Date().toISOString();
  res.json({ success: true, message: "Verified." });
});

apiRouter.post("/admin/payment-gateways", (req, res) => {
  if (!requireStaff(req, res)) return;
  const next = {
    id: db.paymentGateways.length + 1,
    provider: req.body?.provider || "paystack",
    display_name: String(req.body?.display_name || "Gateway"),
    public_key: req.body?.public_key ? String(req.body.public_key) : "",
    secret_key_configured: Boolean(req.body?.secret_key),
    webhook_secret_configured: Boolean(req.body?.webhook_secret),
    configuration: { collection_account_number: String(req.body?.collection_account_number || "") },
    is_enabled: Boolean(req.body?.is_enabled),
    is_default: Boolean(req.body?.is_default),
  };
  db.paymentGateways.push(next);
  res.status(201).json({ success: true, data: next });
});

apiRouter.put("/admin/payment-gateways/:id", (req, res) => {
  if (!requireStaff(req, res)) return;
  const gw = db.paymentGateways.find((g) => g.id === Number(req.params.id));
  if (!gw) return res.status(404).json({ success: false, message: "Gateway not found." });
  if (req.body?.display_name) gw.display_name = String(req.body.display_name);
  if (req.body?.public_key !== undefined) gw.public_key = req.body.public_key ? String(req.body.public_key) : "";
  if (req.body?.is_enabled !== undefined) gw.is_enabled = Boolean(req.body.is_enabled);
  if (req.body?.is_default !== undefined) gw.is_default = Boolean(req.body.is_default);
  return res.json({ success: true, data: gw });
});

apiRouter.put("/admin/payment-gateways/:id/default", (req, res) => {
  if (!requireStaff(req, res)) return;
  db.paymentGateways.forEach((g) => {
    g.is_default = g.id === Number(req.params.id);
  });
  res.json({ success: true });
});

apiRouter.delete("/admin/payment-gateways/:id", (req, res) => {
  if (!requireStaff(req, res)) return;
  const idx = db.paymentGateways.findIndex((g) => g.id === Number(req.params.id));
  if (idx >= 0) db.paymentGateways.splice(idx, 1);
  res.json({ success: true });
});

apiRouter.get("/admin/deposits/payers", (req, res) => {
  if (!requireStaff(req, res)) return;
  const q = String(req.query.search || "").toLowerCase();
  const payers = db.customers
    .filter((c) => !q || c.name.toLowerCase().includes(q) || c.phone.includes(q))
    .map((c) => ({ type: "customer", id: c.id, name: c.name, detail: c.phone }));
  res.json({ success: true, data: payers });
});

apiRouter.get("/admin/deposits", (req, res) => {
  if (!requireStaff(req, res)) return;
  res.json({ success: true, data: [] });
});

apiRouter.post("/admin/deposits", (req, res) => {
  if (!requireStaff(req, res)) return;
  res.status(201).json({ success: true, data: { id: Date.now(), status: "pending" } });
});

apiRouter.post("/admin/deposits/:id/:action", (req, res) => {
  if (!requireStaff(req, res)) return;
  res.json({ success: true });
});

apiRouter.get("/admin/reports/:type", (req, res) => {
  if (!requireStaff(req, res)) return;
  const reportType = req.params.type;
  const period = {
    preset: String(req.query.preset || "this_month"),
    label: "This month",
    from: new Date(Date.now() - 30 * 86400_000).toISOString().slice(0, 10),
    to: new Date().toISOString().slice(0, 10),
    timezone: "Africa/Accra",
    previous: { label: "Previous period", from: "", to: "" },
  };
  let summary: Record<string, unknown> = {};
  let rows: Record<string, unknown>[] = [];
  if (reportType === "catering") {
    summary = { requests: db.cateringRequests.length, awaiting_response: 1, quoted_value: [{ currency: "GHS", amount: "11200.00" }], accepted_value: [] };
    rows = db.cateringRequests.map((c) => ({
      reference: c.reference,
      event_type: c.event_type,
      contact: c.contact_name,
      event_date: c.event_date,
      guests: c.guest_count,
      status: c.status,
      quoted_total: c.budget_estimate,
      currency: "GHS",
      link: "/admin/catering",
    }));
  } else if (reportType === "reservations") {
    summary = { reservations: db.reservations.length, guests: db.reservations.reduce((s, r) => s + r.party_size, 0), confirmed: db.reservations.filter((r) => r.status === "confirmed").length, pending: db.reservations.filter((r) => r.status === "pending").length };
    rows = db.reservations.map((r) => ({
      reference: r.reference,
      guest: r.customer_name,
      party_size: r.party_size,
      seating_area: r.seating_area_name,
      starts_at: r.starts_at,
      status: r.status,
      link: "/admin/reservations",
    }));
  } else if (reportType === "delivery") {
    const deliveries = db.orders.filter((o) => o.order_type === "delivery");
    summary = { deliveries: deliveries.length, completed: deliveries.filter((o) => o.status === "delivered" || o.status === "completed").length, failed: 0, in_transit: deliveries.filter((o) => o.status === "out_for_delivery").length };
    rows = deliveries.map((o) => ({
      reference: o.order_number,
      customer: o.customer_name,
      zone: o.delivery_zone_name || "Accra",
      status: o.status,
      total: o.total_amount.toFixed(2),
      currency: "GHS",
      created_at: o.created_at,
      link: "/admin/orders",
    }));
  } else if (reportType === "customers") {
    summary = { new_customers: db.customers.length, active_customers: db.customers.length, orders_placed: db.orders.length, catering_requests: db.cateringRequests.length };
    rows = db.customers.map((c) => ({
      name: c.name,
      email: c.email || "—",
      phone: c.phone,
      catering_requests: 0,
      reservations: 1,
      documents: 0,
      created_at: c.joined_at,
      link: "/admin/customers",
    }));
  }
  res.json({
    success: true,
    data: {
      period,
      summary,
      rows,
      pagination: { page: 1, last_page: 1, total: rows.length, per_page: 25 },
    },
  });
});

// Fallback for additional admin module list endpoints so sub-pages load cleanly
apiRouter.get("/admin/:module", (req, res) => {
  if (!requireStaff(req, res)) return;
  res.json({ success: true, data: [], meta: { current_page: 1, last_page: 1, total: 0 } });
});
