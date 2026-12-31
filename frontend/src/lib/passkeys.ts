import api from "@/lib/api";
import customerApi from "@/lib/customerApi";

/**
 * Passkey (FIDO2 / WebAuthn) client helpers.
 *
 * The browser and the operating system run the ceremony: they show the native
 * fingerprint, face or screen-lock prompt and sign the server's challenge with a
 * private key that never leaves the authenticator. Nothing here verifies a
 * biometric — the signed assertion is verified by Laravel.
 */

export type PasskeyAccountType = "staff" | "customer";

export type PasskeyChallenge = {
  challenge_id: string;
  token: string;
  expires_at: string;
};

export type PasskeyCeremony = {
  challenge: PasskeyChallenge;
  options: Record<string, unknown>;
};

export type PasskeyDevice = {
  id: string;
  label: string;
  status: "active" | "revoked";
  created_at: string | null;
  last_used_at: string | null;
  revoked_at: string | null;
  type: "passkey";
  backup_eligible: boolean | null;
  backup_status: boolean | null;
  transports: string[];
};

export type PasskeySecurityEvent = {
  event: string;
  occurred_at: string | null;
  ip_address: string | null;
  metadata: Record<string, unknown> | null;
};

export type PasskeySessionPayload = {
  token?: string | null;
  customer?: unknown;
  user?: unknown;
  two_factor_required?: boolean;
  two_factor_enrollment_required?: boolean;
  challenge?: PasskeyChallenge;
  authentication_method?: string;
};

export function passkeysSupported(): boolean {
  return (
    typeof window !== "undefined" &&
    typeof window.PublicKeyCredential !== "undefined" &&
    typeof navigator !== "undefined" &&
    typeof navigator.credentials?.create === "function" &&
    typeof navigator.credentials?.get === "function"
  );
}

export function passkeyClient(accountType: PasskeyAccountType) {
  return accountType === "staff" ? api : customerApi;
}

export function passkeyBase(accountType: PasskeyAccountType): string {
  return accountType === "staff" ? "/auth/passkeys" : "/customer/security/passkeys";
}

export function passkeySecurityEventLabel(event: string): string {
  switch (event) {
    case "webauthn_credential_registered": return "Passkey added";
    case "webauthn_credential_revoked": return "Passkey removed";
    case "webauthn_credentials_revoked_all": return "All passkeys removed";
    case "webauthn_credential_renamed": return "Passkey renamed";
    case "webauthn_authentication_succeeded": return "Signed in with a passkey";
    case "webauthn_authentication_failed": return "Passkey sign-in failed";
    case "webauthn_authentication_challenge_started": return "Passkey sign-in started";
    case "webauthn_registration_challenge_started": return "Passkey setup started";
    case "webauthn_registration_failed": return "Passkey setup failed";
    case "webauthn_reauthentication_succeeded": return "Identity confirmed";
    case "webauthn_reauthentication_failed": return "Identity confirmation failed";
    case "webauthn_unknown_credential_rejected": return "Unknown passkey rejected";
    case "webauthn_revoked_credential_rejected": return "Removed passkey rejected";
    case "webauthn_credential_ownership_mismatch": return "Passkey account mismatch blocked";
    case "webauthn_duplicate_credential_rejected": return "Duplicate passkey rejected";
    case "webauthn_passkey_satisfied_mfa": return "Passkey satisfied the second factor";
    default: return "Passkey activity";
  }
}

function fromBase64Url(value: string): Uint8Array {
  const normalised = value.replace(/-/g, "+").replace(/_/g, "/");
  const padded = normalised + "=".repeat((4 - (normalised.length % 4)) % 4);
  const binary = atob(padded);
  const bytes = new Uint8Array(binary.length);
  for (let index = 0; index < binary.length; index += 1) {
    bytes[index] = binary.charCodeAt(index);
  }
  return bytes;
}

function toBase64Url(value: ArrayBuffer): string {
  const bytes = new Uint8Array(value);
  let binary = "";
  for (let index = 0; index < bytes.length; index += 1) {
    binary += String.fromCharCode(bytes[index]);
  }
  return btoa(binary).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "");
}

type Descriptor = { id: string; type?: string; transports?: string[] };

/** Run `navigator.credentials.create` and return the JSON the server verifies. */
export async function createPasskeyCredential(options: Record<string, unknown>): Promise<Record<string, unknown>> {
  const user = options.user as { id: string } & Record<string, unknown>;
  const exclude = (options.excludeCredentials as Descriptor[] | undefined) ?? [];

  const publicKey = {
    ...options,
    challenge: fromBase64Url(String(options.challenge)),
    user: { ...user, id: fromBase64Url(String(user.id)) },
    excludeCredentials: exclude.map((descriptor) => ({ ...descriptor, id: fromBase64Url(descriptor.id) })),
  } as unknown as PublicKeyCredentialCreationOptions;

  const credential = (await navigator.credentials.create({ publicKey })) as PublicKeyCredential | null;
  if (!credential) {
    throw new Error("The authenticator did not return a credential.");
  }

  const response = credential.response as AuthenticatorAttestationResponse;

  return {
    id: credential.id,
    rawId: toBase64Url(credential.rawId),
    type: credential.type,
    response: {
      clientDataJSON: toBase64Url(response.clientDataJSON),
      attestationObject: toBase64Url(response.attestationObject),
      transports: typeof response.getTransports === "function" ? response.getTransports() : [],
    },
    clientExtensionResults: credential.getClientExtensionResults(),
    authenticatorAttachment: credential.authenticatorAttachment ?? undefined,
  };
}

/** Run `navigator.credentials.get` and return the assertion the server verifies. */
export async function getPasskeyAssertion(options: Record<string, unknown>): Promise<Record<string, unknown>> {
  const allow = (options.allowCredentials as Descriptor[] | undefined) ?? [];

  const publicKey = {
    ...options,
    challenge: fromBase64Url(String(options.challenge)),
    allowCredentials: allow.map((descriptor) => ({ ...descriptor, id: fromBase64Url(descriptor.id) })),
  } as unknown as PublicKeyCredentialRequestOptions;

  const credential = (await navigator.credentials.get({ publicKey })) as PublicKeyCredential | null;
  if (!credential) {
    throw new Error("The authenticator did not return an assertion.");
  }

  const response = credential.response as AuthenticatorAssertionResponse;

  return {
    id: credential.id,
    rawId: toBase64Url(credential.rawId),
    type: credential.type,
    response: {
      clientDataJSON: toBase64Url(response.clientDataJSON),
      authenticatorData: toBase64Url(response.authenticatorData),
      signature: toBase64Url(response.signature),
      userHandle: response.userHandle ? toBase64Url(response.userHandle) : null,
    },
    clientExtensionResults: credential.getClientExtensionResults(),
    authenticatorAttachment: credential.authenticatorAttachment ?? undefined,
  };
}

/**
 * Turn a browser ceremony failure into plain language. A cancelled prompt is
 * never reported as a successful sign-in.
 */
export function passkeyErrorMessage(cause: unknown, fallback: string): string {
  const name = (cause as { name?: string } | null)?.name;

  switch (name) {
    case "NotAllowedError":
      return "The passkey prompt was cancelled or timed out. Try again when you are ready.";
    case "InvalidStateError":
      return "This device already has a passkey registered to your account.";
    case "NotSupportedError":
      return "This browser or device does not support the passkey method that was requested.";
    case "SecurityError":
      if (typeof window !== "undefined" && window.isSecureContext === false) {
        return "This page cannot use passkeys. Open the site over a secure HTTPS address.";
      }
      return "This page cannot use passkeys for this domain. Verify that the server's passkey domain configuration matches this site address.";
    case "AbortError":
      return "The passkey prompt was closed before it finished. Try again.";
    case "ConstraintError":
      return "This device could not create a passkey. Try another device or use your password.";
    default:
      break;
  }

  const responseMessage = (cause as { response?: { data?: { message?: string } } } | null)?.response?.data?.message;
  if (typeof responseMessage === "string" && responseMessage.trim() !== "") {
    return responseMessage;
  }

  const message = (cause as { message?: string } | null)?.message;
  if (typeof message === "string" && message.trim() !== "" && !message.startsWith("Request failed")) {
    return message;
  }

  return fallback;
}
