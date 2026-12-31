<?php

declare(strict_types=1);

namespace Veiled;

use SodiumException;

final class InteractionVerifier
{
    public const HEADER_SIGNATURE = 'X-Signature-Ed25519';
    public const HEADER_TIMESTAMP = 'X-Signature-Timestamp';

    public static function verify(
        string $publicKeyHex,
        string $signatureHex,
        string $timestamp,
        string $rawBody
    ): bool {
        if ($timestamp === '' || !ctype_xdigit($publicKeyHex) || !ctype_xdigit($signatureHex)) {
            return false;
        }

        if (strlen($publicKeyHex) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES * 2) {
            return false;
        }

        if (strlen($signatureHex) !== SODIUM_CRYPTO_SIGN_BYTES * 2) {
            return false;
        }

        $publicKey = hex2bin($publicKeyHex);
        $signature = hex2bin($signatureHex);

        if ($publicKey === false || $signature === false) {
            return false;
        }

        try {
            return sodium_crypto_sign_verify_detached($signature, $timestamp . $rawBody, $publicKey);
        } catch (SodiumException) {
            return false;
        }
    }

    public static function verifyRequest(
        string $publicKeyHex,
        array $headers,
        string $rawBody
    ): bool {
        $signature = self::findHeader($headers, self::HEADER_SIGNATURE);
        $timestamp = self::findHeader($headers, self::HEADER_TIMESTAMP);

        if ($signature === null || $timestamp === null) {
            return false;
        }

        return self::verify($publicKeyHex, $signature, $timestamp, $rawBody);
    }

    private static function findHeader(array $headers, string $name): ?string
    {
        $target = strtolower($name);
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) !== $target) {
                continue;
            }
            if (is_array($value)) {
                $first = $value[0] ?? null;
                return is_scalar($first) ? trim((string) $first) : null;
            }
            return is_scalar($value) ? trim((string) $value) : null;
        }

        return null;
    }
}
