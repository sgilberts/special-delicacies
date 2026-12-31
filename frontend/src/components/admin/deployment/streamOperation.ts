import { getApiBaseUrl } from "@/lib/apiBaseUrl";

export interface StreamResult<T = unknown> {
  success: boolean;
  message: string;
  data?: T;
}

/**
 * Run a synchronisation or build and read its live execution log.
 *
 * The backend answers with server-sent events: one `log` event per output line
 * while the operation runs, then a single `result` event. If the host cannot
 * stream (or the browser has no stream support), the JSON answer is parsed the
 * same way, so the operation still completes and still reports its result.
 */
export async function streamOperation<T>(
  path: string,
  body: Record<string, unknown>,
  onLine: (line: string) => void,
): Promise<StreamResult<T>> {
  const token = sessionStorage.getItem("special_delicacies_token");
  const response = await fetch(`${getApiBaseUrl()}${path}`, {
    method: "POST",
    credentials: "include",
    headers: {
      "Content-Type": "application/json",
      Accept: "text/event-stream, application/json",
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
    },
    body: JSON.stringify(body),
  });

  const contentType = response.headers.get("content-type") ?? "";

  if (!contentType.includes("text/event-stream") || !response.body) {
    const payload = (await response.json().catch(() => null)) as
      | { success?: boolean; message?: string; data?: T }
      | null;

    return {
      success: payload?.success ?? response.ok,
      message: payload?.message ?? (response.ok ? "Operation finished." : `The operation failed (${response.status}).`),
      data: payload?.data,
    };
  }

  const reader = response.body.getReader();
  const decoder = new TextDecoder();
  let buffer = "";
  let result: StreamResult<T> | null = null;

  while (true) {
    const { done, value } = await reader.read();
    if (done) break;
    buffer += decoder.decode(value, { stream: true });

    const chunks = buffer.split("\n\n");
    buffer = chunks.pop() ?? "";

    for (const chunk of chunks) {
      const event = /^event: (.+)$/m.exec(chunk)?.[1]?.trim();
      const data = /^data: (.+)$/m.exec(chunk)?.[1];
      if (!event || !data) continue;
      try {
        const parsed = JSON.parse(data) as { line?: string } & StreamResult<T>;
        if (event === "log" && typeof parsed.line === "string") onLine(parsed.line);
        if (event === "result") result = parsed;
      } catch {
        // A partial frame is ignored; the next chunk completes it.
      }
    }
  }

  return result ?? { success: false, message: "The operation ended without a result. Check the deployment history." };
}
