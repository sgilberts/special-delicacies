/**
 * The message a user should see for a rejected API call: the first field-level
 * validation error when the backend returned one, otherwise the backend's
 * top-level message, otherwise the caller's fallback copy. Used where the
 * backend's own explanation is the only useful feedback (a 422 refusal).
 */
export function apiErrorMessage(cause: unknown, fallback: string): string {
  const data = (
    cause as { response?: { data?: { message?: unknown; errors?: Record<string, unknown> } } } | null | undefined
  )?.response?.data;

  const errors = data?.errors;
  if (errors && typeof errors === "object") {
    for (const value of Object.values(errors)) {
      if (Array.isArray(value) && typeof value[0] === "string" && value[0].trim() !== "") {
        return value[0];
      }
    }
  }

  if (typeof data?.message === "string" && data.message.trim() !== "") {
    return data.message;
  }

  return fallback;
}
