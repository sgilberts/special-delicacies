<?php

namespace Tests\Support;

use ParagonIE\ConstantTime\Base64UrlSafe;

/**
 * A software authenticator for the test suite.
 *
 * It produces real ES256 attestations and assertions — a genuine P-256 key, real
 * CBOR authenticator data, real client data and a real signature — so the
 * backend's cryptographic verification is exercised end to end instead of being
 * mocked. It never represents a physical biometric sensor: the flags it sets are
 * the user-presence and user-verification flags a platform authenticator would
 * report after its own local check.
 */
class SoftwareAuthenticator
{
    private const FLAG_UP = 0x01;

    private const FLAG_UV = 0x04;

    private const FLAG_BE = 0x08;

    private const FLAG_BS = 0x10;

    private const FLAG_AT = 0x40;

    private string $credentialId;

    private string $userHandle = '';

    /** @var resource|\OpenSSLAsymmetricKey */
    private $key;

    /** Test knobs: a wrong origin or RP ID must be rejected by the server. */
    public ?string $originOverride = null;

    public ?string $rpIdOverride = null;

    public ?string $userHandleOverride = null;

    public function __construct(
        private readonly string $rpId,
        private readonly string $origin,
    ) {
        $key = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);

        if ($key === false) {
            throw new \RuntimeException('The test suite could not create an ES256 key.');
        }

        $this->key = $key;
        $this->credentialId = random_bytes(32);
    }

    public static function create(string $rpId, string $origin): self
    {
        return new self($rpId, $origin);
    }

    public function credentialIdBase64(): string
    {
        return Base64UrlSafe::encodeUnpadded($this->credentialId);
    }

    public function userHandle(): string
    {
        return $this->userHandle;
    }

    /**
     * Produce a registration response for the given creation options.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function register(array $options, ?int $flags = null): array
    {
        $this->userHandle = Base64UrlSafe::decodeNoPadding((string) $options['user']['id']);

        $flags ??= self::FLAG_UP | self::FLAG_UV | self::FLAG_AT;

        $clientDataJSON = $this->clientData('webauthn.create', (string) $options['challenge']);
        $authData = $this->authenticatorData($flags, 0, includeCredential: true);

        $attestationObject = $this->cborMap([
            'fmt' => $this->cborText('none'),
            'attStmt' => $this->cborHead(5, 0),
            'authData' => $this->cborBytes($authData),
        ]);

        return [
            'id' => $this->credentialIdBase64(),
            'rawId' => $this->credentialIdBase64(),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientDataJSON),
                'attestationObject' => Base64UrlSafe::encodeUnpadded($attestationObject),
                'transports' => ['internal', 'hybrid'],
            ],
            'clientExtensionResults' => [],
            'authenticatorAttachment' => 'platform',
        ];
    }

    /**
     * Produce an assertion for the given request options.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function assert(array $options, ?int $signCount = 0, ?int $flags = null, bool $corruptSignature = false): array
    {
        $flags ??= self::FLAG_UP | self::FLAG_UV;

        $clientDataJSON = $this->clientData('webauthn.get', (string) $options['challenge']);
        $authData = $this->authenticatorData($flags, $signCount ?? 0);

        $signature = '';
        openssl_sign($authData.hash('sha256', $clientDataJSON, true), $signature, $this->key, OPENSSL_ALGO_SHA256);

        if ($corruptSignature) {
            $signature = str_repeat("\x30", strlen($signature));
        }

        $userHandle = $this->userHandleOverride ?? $this->userHandle;

        return [
            'id' => $this->credentialIdBase64(),
            'rawId' => $this->credentialIdBase64(),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientDataJSON),
                'authenticatorData' => Base64UrlSafe::encodeUnpadded($authData),
                'signature' => Base64UrlSafe::encodeUnpadded($signature),
                'userHandle' => $userHandle !== '' ? Base64UrlSafe::encodeUnpadded($userHandle) : null,
            ],
            'clientExtensionResults' => [],
            'authenticatorAttachment' => 'platform',
        ];
    }

    private function clientData(string $type, string $challenge): string
    {
        return (string) json_encode([
            'type' => $type,
            'challenge' => $challenge,
            'origin' => $this->originOverride ?? $this->origin,
            'crossOrigin' => false,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function authenticatorData(int $flags, int $signCount, bool $includeCredential = false): string
    {
        $authData = hash('sha256', $this->rpIdOverride ?? $this->rpId, true)
            .chr($flags)
            .pack('N', $signCount);

        if ($includeCredential) {
            $authData .= str_repeat("\0", 16) // AAGUID (all zero: unknown authenticator model)
                .pack('n', strlen($this->credentialId))
                .$this->credentialId
                .$this->cosePublicKey();
        }

        return $authData;
    }

    /** COSE_Key for ES256: {1: 2, 3: -7, -1: 1, -2: x, -3: y}. */
    private function cosePublicKey(): string
    {
        $details = openssl_pkey_get_details($this->key);
        // OpenSSL omits leading zero bytes, so pad the fixed-width coordinates.
        $x = str_pad(substr((string) ($details['ec']['x'] ?? ''), -32), 32, "\0", STR_PAD_LEFT);
        $y = str_pad(substr((string) ($details['ec']['y'] ?? ''), -32), 32, "\0", STR_PAD_LEFT);

        if (strlen($x) !== 32 || strlen($y) !== 32) {
            throw new \RuntimeException('Unexpected P-256 key coordinates.');
        }

        return $this->cborMap([
            1 => $this->cborInt(2),
            3 => $this->cborInt(-7),
            -1 => $this->cborInt(1),
            -2 => $this->cborBytes($x),
            -3 => $this->cborBytes($y),
        ]);
    }

    private function cborHead(int $majorType, int $value): string
    {
        $major = $majorType << 5;

        if ($value < 24) {
            return chr($major | $value);
        }

        if ($value < 0x100) {
            return chr($major | 24).chr($value);
        }

        if ($value < 0x10000) {
            return chr($major | 25).pack('n', $value);
        }

        return chr($major | 26).pack('N', $value);
    }

    private function cborInt(int $value): string
    {
        return $value >= 0
            ? $this->cborHead(0, $value)
            : $this->cborHead(1, -1 - $value);
    }

    private function cborBytes(string $bytes): string
    {
        return $this->cborHead(2, strlen($bytes)).$bytes;
    }

    private function cborText(string $text): string
    {
        return $this->cborHead(3, strlen($text)).$text;
    }

    /** @param array<int|string, string> $pairs Raw, already encoded CBOR values. */
    private function cborMap(array $pairs): string
    {
        $encoded = $this->cborHead(5, count($pairs));

        foreach ($pairs as $key => $rawValue) {
            $encoded .= is_int($key) ? $this->cborInt($key) : $this->cborText($key);
            $encoded .= $rawValue;
        }

        return $encoded;
    }
}
