<?php

namespace App\Services\WebAuthn;

use App\Services\RestaurantBranding;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Serializer\SerializerInterface;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * WebAuthn ceremony plumbing around the maintained `web-auth/webauthn-lib`.
 *
 * This class never implements cryptography itself: it builds the creation and
 * request options, and delegates every signature, challenge, origin, RP-ID,
 * user-presence and user-verification check to the library's validators, which
 * run exclusively on the server.
 */
class WebAuthnService
{
    private const CREDENTIAL_TYPE = PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY;

    private const ES256 = -7;

    private const RS256 = -257;

    private CeremonyStepManagerFactory $ceremony;

    private SerializerInterface $serializer;

    public function __construct()
    {
        $this->ceremony = new CeremonyStepManagerFactory;
        $this->ceremony->setAllowedOrigins(array_values((array) config('webauthn.allowed_origins', [])));

        $this->serializer = (new WebauthnSerializerFactory(
            new AttestationStatementSupportManager([new NoneAttestationStatementSupport])
        ))->create();
    }

    public function rpId(): string
    {
        return (string) config('webauthn.rp_id');
    }

    /** Build the registration options, excluding credentials the account already holds. */
    public function creationOptions(Model $account, iterable $existing): PublicKeyCredentialCreationOptions
    {
        $exclude = [];
        foreach ($existing as $credential) {
            $exclude[] = PublicKeyCredentialDescriptor::create(
                self::CREDENTIAL_TYPE,
                \ParagonIE\ConstantTime\Base64UrlSafe::decodeNoPadding($credential->credential_id),
                array_values($credential->transports ?? []),
            );
        }

        return new PublicKeyCredentialCreationOptions(
            rp: $this->relyingParty(),
            user: $this->userEntity($account),
            challenge: random_bytes(32),
            pubKeyCredParams: [
                PublicKeyCredentialParameters::createPk(self::ES256),
                PublicKeyCredentialParameters::createPk(self::RS256),
            ],
            // A discoverable credential (passkey) with mandatory local user
            // verification, so the account can be signed in without typing an
            // identifier and the authenticator must verify the user.
            authenticatorSelection: AuthenticatorSelectionCriteria::create(
                null,
                AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
                AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED,
            ),
            // No attestation is demanded: hardware attestation would exclude
            // ordinary customers and add a privacy cost without adding trust.
            attestation: PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            excludeCredentials: $exclude,
            timeout: (int) config('webauthn.timeout_ms', 60000),
        );
    }

    /** @param list<PublicKeyCredentialDescriptor> $allow */
    public function requestOptions(array $allow = []): PublicKeyCredentialRequestOptions
    {
        return new PublicKeyCredentialRequestOptions(
            challenge: random_bytes(32),
            rpId: $this->rpId(),
            allowCredentials: $allow,
            userVerification: PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            timeout: (int) config('webauthn.timeout_ms', 60000),
        );
    }

    public function credentialDescriptor(string $credentialIdBase64, array $transports = []): PublicKeyCredentialDescriptor
    {
        return PublicKeyCredentialDescriptor::create(
            self::CREDENTIAL_TYPE,
            \ParagonIE\ConstantTime\Base64UrlSafe::decodeNoPadding($credentialIdBase64),
            array_values($transports),
        );
    }

    /** @return array<string, mixed> */
    public function optionsToArray(PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options): array
    {
        return json_decode($this->serializer->serialize($options, 'json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function optionsToJson(PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options): string
    {
        return $this->serializer->serialize($options, 'json');
    }

    public function creationOptionsFromJson(string $json): PublicKeyCredentialCreationOptions
    {
        return $this->serializer->deserialize($json, PublicKeyCredentialCreationOptions::class, 'json');
    }

    public function requestOptionsFromJson(string $json): PublicKeyCredentialRequestOptions
    {
        return $this->serializer->deserialize($json, PublicKeyCredentialRequestOptions::class, 'json');
    }

    public function recordToJson(CredentialRecord $record): string
    {
        return $this->serializer->serialize($record, 'json');
    }

    public function recordFromJson(string $json): CredentialRecord
    {
        return $this->serializer->deserialize($json, CredentialRecord::class, 'json');
    }

    /** @param array<string, mixed> $payload */
    public function credentialFromArray(array $payload): PublicKeyCredential
    {
        try {
            $credential = $this->serializer->denormalize($payload, PublicKeyCredential::class, 'json');
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'credential' => ['The authenticator response could not be read. Try again.'],
            ]);
        }

        if (! $credential instanceof PublicKeyCredential) {
            throw ValidationException::withMessages([
                'credential' => ['The authenticator response could not be read. Try again.'],
            ]);
        }

        return $credential;
    }

    /**
     * Verify a registration attestation. Everything — challenge, origin, RP ID,
     * user presence, user verification, attestation statement and the credential
     * public key — is checked by the library against the server-side options.
     */
    public function verifyRegistration(PublicKeyCredential $credential, PublicKeyCredentialCreationOptions $options): CredentialRecord
    {
        if (! $credential->response instanceof AuthenticatorAttestationResponse) {
            throw ValidationException::withMessages(['credential' => ['That response is not a passkey registration.']]);
        }

        try {
            return AuthenticatorAttestationResponseValidator::create($this->ceremony->creationCeremony())
                ->check($credential->response, $options, $this->rpId());
        } catch (\Throwable $exception) {
            report($exception);

            throw ValidationException::withMessages([
                'credential' => ['The passkey registration could not be verified. Start again.'],
            ]);
        }
    }

    /**
     * Verify an authentication assertion against the stored public key.
     */
    public function verifyAssertion(
        CredentialRecord $record,
        PublicKeyCredential $credential,
        PublicKeyCredentialRequestOptions $options,
        ?string $userHandle,
    ): CredentialRecord {
        if (! $credential->response instanceof AuthenticatorAssertionResponse) {
            throw ValidationException::withMessages(['credential' => ['That response is not a passkey sign-in.']]);
        }

        try {
            return AuthenticatorAssertionResponseValidator::create($this->ceremony->requestCeremony())
                ->check($record, $credential->response, $options, $this->rpId(), $userHandle);
        } catch (\Throwable $exception) {
            report($exception);

            throw ValidationException::withMessages([
                'credential' => ['That passkey could not be verified. Try again or use your password.'],
            ]);
        }
    }

    private function relyingParty(): PublicKeyCredentialRpEntity
    {
        return PublicKeyCredentialRpEntity::create(
            (string) (config('webauthn.rp_name') ?: app(RestaurantBranding::class)->name()),
            $this->rpId(),
        );
    }

    private function userEntity(Model $account): PublicKeyCredentialUserEntity
    {
        $name = (string) ($account->getAttribute('email') ?: $account->getAttribute('phone') ?: ('account-'.$account->getKey()));

        return PublicKeyCredentialUserEntity::create(
            $name,
            $account->passkeyUserHandle(),
            (string) ($account->getAttribute('name') ?: $name),
        );
    }
}
