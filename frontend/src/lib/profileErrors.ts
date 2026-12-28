/** What a rejected registration or profile save means for the person. */
export interface ProfileSaveFailure {
  /** The number is verified on another account: explained in its own dialog. */
  phoneTaken: boolean;
  message: string;
}

export function profileSaveFailure(cause: unknown, fallback: string): ProfileSaveFailure {
  const data = (cause as { response?: { data?: { code?: string; message?: string; errors?: Record<string, string[]> } } })?.response?.data;
  return {
    phoneTaken: data?.code === "phone_already_verified",
    message: Object.values(data?.errors ?? {})[0]?.[0] || data?.message || fallback,
  };
}
