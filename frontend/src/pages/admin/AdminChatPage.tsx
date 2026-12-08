import { useCallback, useEffect, useRef, useState, type FormEvent } from "react";
import { ArrowLeft, MessageCircle, RefreshCw, Send } from "lucide-react";
import api from "@/lib/api";
import echo from "@/lib/echo";
import { useAuth } from "@/app/providers/useAuth";
import { useFocusParam } from "@/hooks/useFocusHighlight";
import { EmptyState, PageHeader, Panel, StatusPill, buttonPrimary, buttonSecondary, inputClass } from "@/components/inventory/InventoryUi";

type ChatMessage = {
  id: number;
  author_kind: "visitor" | "staff";
  body: string | null;
  created_at: string;
};

type ConversationSummary = {
  public_id: string;
  visitor_name: string;
  visitor_email: string;
  status: string;
  updated_at: string;
  latest_message?: { id: number; author_kind: string; body: string | null } | null;
};

export default function AdminChatPage() {
  const { user } = useAuth();
  const [conversations, setConversations] = useState<ConversationSummary[]>([]);
  const [activeId, setActiveId] = useState<string>("");
  const [messages, setMessages] = useState<ChatMessage[]>([]);
  const [mobileShowThread, setMobileShowThread] = useState(false);
  const [reply, setReply] = useState("");
  const [sending, setSending] = useState(false);
  const [listLoading, setListLoading] = useState(true);
  const [threadLoading, setThreadLoading] = useState(false);
  const [listError, setListError] = useState("");
  const [threadError, setThreadError] = useState("");

  const loadList = useCallback(async () => {
    try {
      const res = await api.get<{ data: ConversationSummary[] }>("/admin/chat/conversations");
      const list = Array.isArray(res.data.data) ? res.data.data : [];
      setConversations(list);
      setListError("");
      setActiveId((current) =>
        current && list.some((conversation) => conversation.public_id === current)
          ? current
          : list[0]?.public_id ?? "",
      );
    } catch {
      setListError("We could not load guest conversations. Please try again.");
    } finally {
      setListLoading(false);
    }
  }, []);

  const loadThread = useCallback(async (id: string, silent = false) => {
    if (!id) {
      setMessages([]);
      return;
    }
    if (!silent) setThreadLoading(true);
    try {
      const res = await api.get<{ data: { messages?: ChatMessage[] } }>(`/admin/chat/conversations/${id}`);
      setMessages(Array.isArray(res.data.data?.messages) ? res.data.data.messages : []);
      setThreadError("");
    } catch {
      if (!silent) setThreadError("We could not load this conversation. Select it again or refresh.");
    } finally {
      if (!silent) setThreadLoading(false);
    }
  }, []);

  useEffect(() => {
    void loadList();
  }, [loadList]);

  useEffect(() => {
    void loadThread(activeId);
  }, [activeId, loadThread]);

  // A notification's contextual action opens the exact support conversation.
  const focusedConversation = useFocusParam("conversation");
  useEffect(() => {
    if (!focusedConversation) return;
    if (conversations.some((conversation) => conversation.public_id === focusedConversation)) {
      setActiveId(focusedConversation);
      setMobileShowThread(true);
    }
  }, [focusedConversation, conversations]);

  // One shared refresh routine so the realtime handler and the polling fallback
  // never create duplicate subscriptions or stale closures.
  const refreshRef = useRef<() => void>(() => undefined);
  useEffect(() => {
    refreshRef.current = () => {
      void loadList();
      if (activeId) void loadThread(activeId, true);
    };
  }, [activeId, loadList, loadThread]);

  useEffect(() => {
    if (!user?.id) return;
    const channelName = `chat.staff.${user.id}`;
    const channel = echo.private(channelName);
    const handler = () => refreshRef.current();
    channel.listen(".chat.message.sent", handler);
    return () => {
      channel.stopListening(".chat.message.sent", handler);
      echo.leave(channelName);
    };
  }, [user?.id]);

  // Documented fallback when no broadcast server is configured.
  useEffect(() => {
    const timer = window.setInterval(() => refreshRef.current(), 15_000);
    return () => window.clearInterval(timer);
  }, []);

  const active = conversations.find((c) => c.public_id === activeId) ?? null;

  const sendReply = async (e: FormEvent) => {
    e.preventDefault();
    if (!active || !reply.trim()) return;
    setSending(true);
    setThreadError("");
    try {
      const res = await api.post<{ data: ChatMessage }>(`/admin/chat/conversations/${active.public_id}/messages`, {
        body: reply.trim(),
      });
      setReply("");
      const created = res.data.data;
      if (created) {
        setMessages((current) =>
          current.some((message) => message.id === created.id) ? current : [...current, created],
        );
      }
      await loadList();
    } catch {
      setThreadError("Your reply could not be sent. Check the connection and try again.");
    } finally {
      setSending(false);
    }
  };

  return (
    <div className="space-y-6">
      <PageHeader
        title="Guest Live Chat"
        subtitle="Respond in real time to guest menu, delivery, and catering questions."
        actions={
          <button type="button" onClick={() => void loadList()} className={buttonSecondary}>
            <RefreshCw className="h-4 w-4" /> Refresh
          </button>
        }
      />

      {listError && (
        <div role="alert" className="rounded-2xl border border-rose-500/30 bg-rose-500/10 p-4 text-sm text-rose-700 dark:text-rose-300">
          {listError}
        </div>
      )}

      {listLoading ? (
        <Panel>
          <p className="py-10 text-center text-sm text-[var(--color-text-secondary)]">Loading guest conversations…</p>
        </Panel>
      ) : conversations.length === 0 && !listError ? (
        <Panel>
          <EmptyState message="No guest chat conversations yet. Messages started via the website chat widget appear here." />
        </Panel>
      ) : conversations.length > 0 ? (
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
                    <span className="truncate font-semibold text-[var(--color-text)]">{conv.visitor_name}</span>
                    <StatusPill label={conv.status} tone={conv.status === "open" ? "info" : "neutral"} />
                  </div>
                  <p className="mt-1 truncate text-xs text-[var(--color-text-secondary)]">
                    {conv.latest_message?.body || "New thread"}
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
                    <p className="truncate font-display text-sm font-bold text-[var(--color-text)]">{active.visitor_name}</p>
                    <p className="truncate text-xs text-[var(--color-text-secondary)]">{active.visitor_email}</p>
                  </div>
                </div>

                {threadError && (
                  <p role="alert" className="mt-3 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-xs text-rose-700 dark:text-rose-300">
                    {threadError}
                  </p>
                )}

                <div className="my-4 max-h-80 min-h-24 space-y-2.5 overflow-y-auto pr-1">
                  {threadLoading ? (
                    <p className="py-8 text-center text-sm text-[var(--color-text-secondary)]">Loading messages…</p>
                  ) : messages.length === 0 ? (
                    <p className="py-8 text-center text-sm text-[var(--color-text-secondary)]">No messages in this conversation yet.</p>
                  ) : (
                    messages.map((m) => (
                      <div
                        key={m.id}
                        className={`max-w-[85%] rounded-2xl px-4 py-2.5 text-sm shadow-xs ${
                          m.author_kind === "staff"
                            ? "ml-auto rounded-br-sm bg-[var(--color-accent)] text-[var(--color-on-accent)]"
                            : "rounded-bl-sm border border-[var(--color-border)] bg-[var(--color-surface-secondary)] text-[var(--color-text)]"
                        }`}
                      >
                        <p>{m.body || "Attachment"}</p>
                      </div>
                    ))
                  )}
                </div>

                <form onSubmit={sendReply} className="flex gap-2">
                  <label htmlFor="chat-reply" className="sr-only">Staff reply</label>
                  <input id="chat-reply" value={reply} onChange={(e) => setReply(e.target.value)} placeholder="Type staff reply..." className={inputClass} />
                  <button type="submit" disabled={sending || !reply.trim()} className={buttonPrimary}>
                    <Send className="h-4 w-4" /> {sending ? "Sending…" : "Send"}
                  </button>
                </form>
              </>
            ) : (
              <EmptyState message="Select a conversation." />
            )}
          </Panel>
        </div>
      ) : null}
    </div>
  );
}
