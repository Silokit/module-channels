<?php

declare(strict_types=1);

namespace SiloKit\Channels;

use SiloKit\Contracts\Channels\ChannelRules;
use SiloKit\Contracts\Identifier\SiloId;

/**
 * Rule channels.sealing: the sender, the content and an image's provider reference (D67) sealed together with XChaCha20-Poly1305 under the Silo's
 * key (HKDF from a vault secret), bound to the message's own fields. The current key seals; earlier keys still
 * open messages received before a rotation.
 *
 * @internal
 */
final class InboundSealer
{
    /** @param array<string, string> $secrets key_id => secret (at least 32 bytes) */
    public function __construct(#[\SensitiveParameter] private readonly array $secrets, private readonly string $currentKeyId)
    {
        if (!isset($secrets[$currentKeyId])) {
            throw new \InvalidArgumentException('The current sealing key is not among the sealing secrets.');
        }
        foreach ($secrets as $id => $secret) {
            if (preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/D', (string) $id) !== 1 || \strlen($secret) < 32) {
                throw new \InvalidArgumentException('A sealing key id is 1–32 lowercase characters and its secret at least 32 bytes.');
            }
        }
    }

    public function keyId(): string
    {
        return $this->currentKeyId;
    }

    /** @param array<string, mixed> $row with inbound_id, silo_id, connection_id, provider_message_ref, key_id */
    /** @param array{ref: string, sha256: ?string}|null $media an image's provider reference, never handed on */
    public function seal(array $row, #[\SensitiveParameter] string $sender, #[\SensitiveParameter] array $content, #[\SensitiveParameter] ?array $media = null): string
    {
        $key = ChannelRules::sealKey($this->secrets[$row['key_id']] ?? throw new \LogicException('Unknown sealing key.'), SiloId::of($row['silo_id']));
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $plain = json_encode(['sender' => $sender, 'content' => $content] + ($media !== null ? ['media' => $media] : []), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        try {
            return $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, ChannelRules::associatedData($row), $nonce, $key);
        } finally {
            sodium_memzero($plain);
            sodium_memzero($key);
        }
    }

    /**
     * @param array<string, mixed> $row the stored row
     * @return array{0: string, 1: array<string, mixed>, 2: array{ref: string, sha256: ?string}|null}|null sender, content and an
     *         image's provider reference, or null when it cannot be opened
     */
    public function open(array $row): ?array
    {
        $sealed = $row['sealed'] ?? null;
        $secret = $this->secrets[$row['key_id']] ?? null;
        $n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if (!\is_string($sealed) || $secret === null || \strlen($sealed) <= $n) {
            return null;
        }
        $key = ChannelRules::sealKey($secret, SiloId::of($row['silo_id']));
        try {
            $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($sealed, $n), ChannelRules::associatedData($row), substr($sealed, 0, $n), $key);
        } catch (\SodiumException) {
            $plain = false;
        } finally {
            sodium_memzero($key);
        }
        if ($plain === false) {
            return null;
        }
        $data = json_decode($plain, true);
        sodium_memzero($plain);

        return \is_array($data) && \is_string($data['sender'] ?? null) && \is_array($data['content'] ?? null)
            ? [$data['sender'], $data['content'], \is_array($data['media'] ?? null) ? $data['media'] : null] : null;
    }
}
