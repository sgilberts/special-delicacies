import { useCallback, useEffect, useState, type FormEvent } from "react";
import { ArrowLeft, MessageCircle, Send } from "lucide-react";
import api from "@/lib/api";
import { EmptyState, PageHeader, Panel, StatusPill, buttonPrimary, inputClass } from "@/components/inventory/InventoryUi";

type ChatMessage = {
  id: number;
  author_kind: "visitor" | "staff";
  body: string;
  created_at: string;
};

type Conversation = {
  public_id: string;
  visitor_name: string;
  visitor_email: string;
  status: string;
  updated_at: string;
  messages: ChatMessage[];
};

export default function AdminChatPage() {
  const [conversations, setConversations] = useState<Conversation[]>([]);
  const [activeId, setActiveId] = useState<string>("");
  const [mobileShowThread, setMobileShowThread] = useState(false);
  const [reply, setReply] = useState("");
  const [sending, setSending] = useState(false);

  const load = useCallback(async () => {
    const res = await api.get<{ data: Conversation[] }>("/admin/chat/conversations");
    const list = res.data.data || [];
    setConversations(list);
    if (!activeId && list[0]) setActiveId(list[0].public_id);
  }, [activeId]);

  useEffect(() => {
    void load();
  }, [load]);

  const active = conversations.find((c) => c.public_id === activeId) ?? conversations[0] ?? null;

  const sendReply = async (e: FormEvent) => {
    e.preventDefault();
    if (!active || !reply.trim()) return;
    setSending(true);
    try {
      await api.post(`/admin/chat/conversations/${active.public_id}/messages`, { body: reply.trim() });
      setReply("");
      await load();
    } finally {
      setSending(false);
    }
  };

  return (
    <div className="space-y-6">
      <PageHeader title="Guest Live Chat" subtitle="Respond in real time to guest menu, delivery, and catering questions." />

      {conversations.length === 0 ? (
        <Panel>
          <EmptyState message="No guest chat conversations yet. Messages started via the website chat widget appear here." />
        </Panel>
      ) : (
        <div className="grid gap-4 lg:grid-cols-3">
          {/* Conversation list */}
          <Panel className={`space-y-2.5 ${mobileShowThread ? "hidden lg:block" : "block"}`}>
            <h2 className="font-display text-sm font-bold text-[var(--color-text)]">Conversations ({conversations.length})</h2>
            <div className="space-y-2">
              {conversations.map((conv) => (
                <button
                  key={conv.public_id}
                  type="button"
                  onClick={() => {
                    setActiveId(conv.public_id);
                    setMobileShowThread(true);
                  }}
                  className={`w-full rounded-2xl border p-3.5 text-left transition-all ${
                    conv.public_id === active?.public_id
                      ? "border-[var(--color-accent)] bg-[var(--accent-bg)]"
                      : "border-[var(--color-border)] bg-[var(--color-surface)] hover:border-[var(--color-accent)]"
                  }`}
                >
                  <div className="flex items-center justify-between gap-2">
                    <span className="font-semibold text-[var(--color-text)] truncate">{conv.visitor_name}</span>
                    <StatusPill label={conv.status} tone="info" />
                  </div>
                  <p className="mt-1 truncate text-xs text-[var(--color-text-secondary)]">
                    {conv.messages[conv.messages.length - 1]?.body || "New thread"}
                  </p>
                </button>
              ))}
            </div>
          </Panel>

          {/* Active thread */}
          <Panel className={`flex flex-col justify-between lg:col-span-2 ${mobileShowThread ? "block" : "hidden lg:flex"}`}>
            {active ? (
              <>
                <div className="flex items-center gap-2.5 border-b border-[var(--color-border)] pb-3.5">
                  <button
                    type="button"
                    onClick={() => setMobileShowThread(false)}
                    aria-label="Back to conversation list"
                    className="grid h-9 w-9 place-items-center rounded-xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)] text-[var(--color-text)] lg:hidden"
                  >
                    <ArrowLeft className="h-4 w-4" />
                  </button>
                  <span className="grid h-9 w-9 place-items-center rounded-xl bg-[var(--accent-bg)] text-[var(--color-accent)]">
                    <MessageCircle className="h-4 w-4" />
                  </span>
                  <div className="min-w-0">
                    <p className="font-display text-sm font-bold text-[var(--color-text)] truncate">{active.visitor_name}</p>
                    <p className="text-xs text-[var(--color-text-secondary)] truncate">{active.visitor_email}</p>
                  </div>
                </div>

                <div className="my-4 max-h-80 space-y-2.5 overflow-y-auto pr-1">
                  {active.messages.map((m) => (
                    <div
                      key={m.id}
                      className={`max-w-[85%] rounded-2xl px-4 py-2.5 text-sm shadow-xs ${
                        m.author_kind === "staff"
                          ? "ml-auto rounded-br-sm bg-[var(--color-accent)] text-[var(--color-on-accent)]"
                          : "rounded-bl-sm border border-[var(--color-border)] bg-[var(--color-surface-secondary)] text-[var(--color-text)]"
                      }`}
                    >
                      <p>{m.body}</p>
                    </div>
                  ))}
                </div>

                <form onSubmit={sendReply} className="flex gap-2">
                  <input value={reply} onChange={(e) => setReply(e.target.value)} placeholder="Type staff reply..." className={inputClass} />
                  <button type="submit" disabled={sending} className={buttonPrimary}>
                    <Send className="h-4 w-4" /> Send
                  </button>
                </form>
              </>
            ) : (
              <EmptyState message="Select a conversation." />
            )}
          </Panel>
        </div>
      )}
    </div>
  );
}
