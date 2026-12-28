/** What a rejected registration or profile save means for the person. */
export interface ProfileSaveFailure {
  /** The number is verified on another account: explained in its own dialog. */
  phoneTaken: boolean;
  message: string;
}

/** Staff replaced a number its holder had verified, so the API wants a reason first. */
export function needsPhoneChangeReason(cause: unknown): boolean {
  return (cause as { response?: { data?: { code?: string } } })?.response?.data?.code === "phone_override_reason_required";
}

export function profileSaveFailure(cause: unknown, fallback: string): ProfileSaveFailure {
  const data = (cause as { response?: { data?: { code?: string; message?: string; errors?: Record<string, string[]> } } })?.response?.data;
  return {
    phoneTaken: data?.code === "phone_already_verified",
    message: Object.values(data?.errors ?? {})[0]?.[0] || data?.message || fallback,
  };
}
