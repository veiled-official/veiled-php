<?php

declare(strict_types=1);

if (file_exists(__DIR__ . '/../../vendor/autoload.php')) {
    require_once __DIR__ . '/../../vendor/autoload.php';
} else {
    require_once __DIR__ . '/../../src/RestException.php';
    require_once __DIR__ . '/../../src/RestClient.php';
    require_once __DIR__ . '/../../src/GatewayClient.php';
    require_once __DIR__ . '/../../src/InteractionVerifier.php';
    require_once __DIR__ . '/../../compat/DiscordPhpCompat.php';
}

use Veiled\GatewayClient;
use Veiled\InteractionVerifier;
use Veiled\RestClient;

$token = getenv('VEILED_BOT_TOKEN') ?: '';
if ($token === '') {
    fwrite(STDERR, "Set VEILED_BOT_TOKEN before running the reference bot.\n");
    exit(1);
}

$apiBase = getenv('VEILED_API_BASE') ?: RestClient::DEFAULT_API_BASE;
$gatewayUrl = getenv('VEILED_GATEWAY_URL') ?: GatewayClient::DEFAULT_GATEWAY_URL;
$publicKey = getenv('VEILED_PUBLIC_KEY') ?: '';

$rest = new RestClient($token, $apiBase);
$me = $rest->getCurrentUser();
$botId = (string) ($me['id'] ?? 'unknown');
$username = (string) ($me['username'] ?? 'veiled-bot');

fwrite(STDOUT, sprintf("[REST] Logged in as %s (%s)\n", $username, $botId));

if ($botId !== 'unknown') {
    $rest->bulkOverwriteGlobalApplicationCommands($botId, [
        [
            'name' => 'ping',
            'description' => 'Check Veiled PHP bot latency',
            'type' => 1,
        ],
    ]);
    fwrite(STDOUT, "[REST] Registered /ping global slash command\n");
}

if ($publicKey !== '') {
    $sampleValid = InteractionVerifier::verify($publicKey, str_repeat('00', 64), '1700000000', '{}');
    fwrite(STDOUT, sprintf("[Ed25519] Verifier initialized (sample check=%s)\n", $sampleValid ? 'true' : 'false'));
}

$intents = GatewayClient::INTENT_GUILDS
    | GatewayClient::INTENT_GUILD_MESSAGES
    | GatewayClient::INTENT_MESSAGE_CONTENT
    | GatewayClient::INTENT_GUILD_MESSAGE_POLLS;

$gateway = new GatewayClient($token, $intents, $gatewayUrl);
$gateway->onDispatch(static function (string $event, array $data) use ($rest): void {
    if ($event === 'READY') {
        $sessionId = (string) ($data['session_id'] ?? '');
        fwrite(STDOUT, sprintf("[Gateway] READY (session=%s)\n", $sessionId));
        return;
    }

    if ($event === 'MESSAGE_CREATE') {
        $content = trim((string) ($data['content'] ?? ''));
        $channelId = (string) ($data['channel_id'] ?? '');
        $author = is_array($data['author'] ?? null) ? $data['author'] : [];
        if (($author['bot'] ?? false) === true || $channelId === '') {
            return;
        }

        if ($content === '!ping') {
            $rest->createMessage($channelId, ['content' => 'Pong from veiled-php!']);
        } elseif ($content === '!poll') {
            $rest->createPoll($channelId, [
                'question' => ['text' => 'Favorite PHP version?'],
                'answers' => [
                    ['poll_media' => ['text' => 'PHP 8.3']],
                    ['poll_media' => ['text' => 'PHP 8.4']],
                ],
                'duration' => 24,
            ]);
        }
    }
});

fwrite(STDOUT, "[Gateway] Connecting to {$gatewayUrl}\n");
$gateway->connect();
$gateway->run();
