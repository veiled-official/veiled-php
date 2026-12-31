# Changelog

All notable changes to `veiled-official/veiled-php` will be documented in this file.

## [1.0.0] - 2026-12-31

### Added
- `Veiled\RestClient`: Full Veiled REST API v10 client covering users (`@me`), guilds, channels, messages CRUD + multipart uploads, polls, application commands & permissions v2, members (`guilds.join`, `flags`, bulk-ban, prune), soundboard CRUD + float volume + send, AutoMod CRUD, audit logs, stage instances, webhooks CRUD + execute, role connections metadata, and test entitlements.
- Automatic `429 Retry-After` backoff and RFC 3986 URL-encoded `X-Audit-Log-Reason` support.
- `Veiled\GatewayClient`: Raw Gateway v10 (`?v=10&encoding=json&compress=zlib-stream`) RFC 6455 WebSocket client with persistent `inflate_init(ZLIB_ENCODING_DEFLATE)` stream decompression, `HELLO`, `IDENTIFY`, `HEARTBEAT`/`HEARTBEAT_ACK`, `RESUME`, `REQUEST_GUILD_MEMBERS`, and `VOICE_STATE_UPDATE`.
- `Veiled\InteractionVerifier`: Native libsodium `sodium_crypto_sign_verify_detached` Ed25519 signature verification.
- `Veiled\Compat\DiscordPhpCompat`: Zero-code-change URL rewriting and endpoint configuration helper for `DiscordPHP`.
- Open-source reference bot (`examples/reference-bot/bot.php`) and self-contained conformance test suite (`tests/ConformanceTest.php`).
