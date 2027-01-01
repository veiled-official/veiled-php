# veiled-php

Official PHP 8.2+ Bot API v10 & Gateway v10 SDK for [Veiled](https://veiled.lol), built on PHP's native stdlib with zero external runtime dependencies and a drop-in `DiscordPHP` migration helper.

[![CI](https://github.com/veiled-official/veiled-php/actions/workflows/ci.yml/badge.svg)](https://github.com/veiled-official/veiled-php/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)

## Features

- **Zero external runtime dependencies** — uses PHP 8.2+ stdlib (`ext-curl` with `stream_context_create` fallback, `ext-zlib`, `ext-sodium`, `ext-json`, and a built-in RFC 6455 WebSocket client).
- **Full REST v10 coverage** — Users (`@me`), Guilds, Channels, Messages CRUD + multipart file uploads, Polls (create/voters/expire), Application Commands & Permissions v2, Members (`guilds.join`, `flags`, bulk-ban, prune), Soundboard (CRUD + float volume + send), AutoMod CRUD, Audit Logs, Stage Instances, Webhooks CRUD + execute, Role Connections Metadata, and Test Entitlements.
- **Automatic Rate Limit & Audit Log Handling** — Transparent `429 Retry-After` backoff and RFC 3986 URL-encoded `X-Audit-Log-Reason` headers.
- **Raw Gateway v10 (`zlib-stream`)** — Persistent `inflate_init(ZLIB_ENCODING_DEFLATE)` transport decompression, `HELLO`, `IDENTIFY`, `HEARTBEAT` / `HEARTBEAT_ACK`, `RESUME`, `REQUEST_GUILD_MEMBERS`, and `VOICE_STATE_UPDATE`.
- **Native Ed25519 Interaction Verification** — `InteractionVerifier::verify()` and `verifyRequest()` powered by `sodium_crypto_sign_verify_detached`.
- **Zero-Code-Change `DiscordPHP` Migration** — `Veiled\Compat\DiscordPhpCompat` rewrites `discord.com/api/v10` → `api.veiled.lol/api/v10`, `gateway.discord.gg` → `gateway.veiled.lol`, and `cdn.discordapp.com` → `cdn.veiled.lol`.

## Installation

Until the Packagist release is published, install from the repository checkout or the matching GitHub Release archive.

```bash
git clone https://github.com/veiled-official/veiled-php.git
cd veiled-php
composer dump-autoload
```

After Packagist publication, the equivalent dependency is `composer require veiled-official/veiled-php`.

## Quick Start

```php
<?php

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use Veiled\GatewayClient;
use Veiled\RestClient;

$token = getenv('VEILED_BOT_TOKEN') ?: '';
$rest = new RestClient($token);

$me = $rest->getCurrentUser();
echo "Logged in as {$me['username']} ({$me['id']})\n";

$gateway = new GatewayClient(
    $token,
    GatewayClient::INTENT_GUILDS | GatewayClient::INTENT_GUILD_MESSAGES | GatewayClient::INTENT_MESSAGE_CONTENT
);

$gateway->onDispatch(static function (string $event, array $data): void {
    echo "Event: {$event}\n";
});

$gateway->connect();
$gateway->run();
```

## Zero-Code-Change `DiscordPHP` Migration

```php
<?php

use Veiled\Compat\DiscordPhpCompat;

$apiUrl = DiscordPhpCompat::rewriteUrl('https://discord.com/api/v10/users/@me');
// => https://api.veiled.lol/api/v10/users/@me

$cdnUrl = DiscordPhpCompat::rewriteUrl('https://cdn.discordapp.com/avatars/123/abc.png');
// => https://cdn.veiled.lol/avatars/123/abc.png

$options = DiscordPhpCompat::discordPhpOptions(getenv('VEILED_BOT_TOKEN') ?: '');
```

## Reference Bot

See [examples/reference-bot/bot.php](examples/reference-bot/bot.php) for a runnable bot demonstrating REST v10, Gateway v10 (`zlib-stream`), slash commands, polls, and Ed25519 interaction verification.

## Testing & Linting

```bash
composer lint
php tests/ConformanceTest.php
```

## License

MIT — see [LICENSE](LICENSE).
