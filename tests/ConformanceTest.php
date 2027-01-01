<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/RestException.php';
require_once __DIR__ . '/../src/RestClient.php';
require_once __DIR__ . '/../src/GatewayClient.php';
require_once __DIR__ . '/../src/InteractionVerifier.php';
require_once __DIR__ . '/../compat/DiscordPhpCompat.php';

use Veiled\Compat\DiscordPhpCompat;
use Veiled\GatewayClient;
use Veiled\InteractionVerifier;
use Veiled\RestClient;

final class ConformanceTest
{
    private int $passed = 0;
    private int $failed = 0;

    public function run(): int
    {
        $tests = [
            'testEd25519SignAndVerify',
            'testZlibStreamInflate',
            'testRestoreSession',
            'testDiscordPhpCompatUrlRewriting',
            'testLiveLoopbackRestV10And429Backoff',
        ];

        foreach ($tests as $test) {
            try {
                $this->{$test}();
                $this->passed++;
                fwrite(STDOUT, "[PASS] {$test}\n");
            } catch (Throwable $e) {
                $this->failed++;
                fwrite(STDERR, "[FAIL] {$test}: {$e->getMessage()}\n");
            }
        }

        fwrite(STDOUT, sprintf("\nSummary: %d passed, %d failed\n", $this->passed, $this->failed));
        return $this->failed === 0 ? 0 : 1;
    }

    private function assertTrue(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    private function assertSame(mixed $expected, mixed $actual, string $message): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException(sprintf(
                '%s (expected %s, got %s)',
                $message,
                var_export($expected, true),
                var_export($actual, true)
            ));
        }
    }

    private function testEd25519SignAndVerify(): void
    {
        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);
        $publicKeyHex = bin2hex($publicKey);

        $timestamp = '1735689600';
        $body = '{"type":1,"id":"999"}';
        $signatureHex = bin2hex(sodium_crypto_sign_detached($timestamp . $body, $secretKey));

        $this->assertTrue(
            InteractionVerifier::verify($publicKeyHex, $signatureHex, $timestamp, $body),
            'Valid Ed25519 signature must verify'
        );

        $this->assertTrue(
            InteractionVerifier::verifyRequest($publicKeyHex, [
                'x-signature-ed25519' => $signatureHex,
                'X-Signature-Timestamp' => $timestamp,
            ], $body),
            'Case-insensitive header verification must succeed'
        );

        $this->assertTrue(
            !InteractionVerifier::verify($publicKeyHex, $signatureHex, $timestamp, '{"type":2,"id":"999"}'),
            'Tampered body must fail verification'
        );

        $this->assertTrue(
            !InteractionVerifier::verify($publicKeyHex, $signatureHex, '1735689601', $body),
            'Tampered timestamp must fail verification'
        );

        $this->assertTrue(
            !InteractionVerifier::verify('zzzz', $signatureHex, $timestamp, $body),
            'Malformed public key hex must return false'
        );
    }

    private function testRestoreSession(): void
    {
        $gateway = new GatewayClient('test-token');
        $gateway->restoreSession('session', 42);
        try {
            $gateway->restoreSession('', -1);
            throw new RuntimeException('Invalid session accepted');
        } catch (RuntimeException $e) {
            $this->assertSame('Restore a valid session before connecting', $e->getMessage(), 'session validation');
        }
    }
    private function testZlibStreamInflate(): void
    {
        $gw = new GatewayClient('test-token');
        $deflater = deflate_init(ZLIB_ENCODING_DEFLATE);
        $this->assertTrue($deflater !== false, 'deflate_init must succeed');

        $payload1 = json_encode(['op' => 10, 'd' => ['heartbeat_interval' => 41250]], JSON_THROW_ON_ERROR);
        $payload2 = json_encode(['op' => 0, 's' => 1, 't' => 'READY', 'd' => ['session_id' => 'sess_abc']], JSON_THROW_ON_ERROR);
        $payload3 = json_encode(['op' => 0, 's' => 2, 't' => 'MESSAGE_CREATE', 'd' => ['content' => 'hello zlib-stream']], JSON_THROW_ON_ERROR);

        $compressed1 = deflate_add($deflater, $payload1, ZLIB_SYNC_FLUSH);
        $compressed2 = deflate_add($deflater, $payload2, ZLIB_SYNC_FLUSH);
        $compressed3 = deflate_add($deflater, $payload3, ZLIB_SYNC_FLUSH);

        $this->assertTrue(is_string($compressed1) && is_string($compressed2) && is_string($compressed3), 'deflate_add must return strings');

        $this->assertSame($payload1, $gw->inflateChunk($compressed1), 'Frame 1 must inflate identically');

        $half = (int) floor(strlen($compressed2) / 2);
        $this->assertSame(null, $gw->inflateChunk(substr($compressed2, 0, $half)), 'Partial chunk must buffer and return null');
        $this->assertSame($payload2, $gw->inflateChunk(substr($compressed2, $half)), 'Completed split frame 2 must inflate identically');

        $this->assertSame($payload3, $gw->inflateChunk($compressed3), 'Frame 3 must inflate with persistent stream context');
    }

    private function testDiscordPhpCompatUrlRewriting(): void
    {
        $this->assertSame(
            'https://api.veiled.lol/api/v10/users/@me',
            DiscordPhpCompat::rewriteUrl('https://discord.com/api/v10/users/@me'),
            'discord.com/api/v10 rewrite'
        );

        $this->assertSame(
            'https://api.veiled.lol/api/v10/channels/123/messages?limit=10',
            DiscordPhpCompat::rewriteUrl('https://discordapp.com/api/v9/channels/123/messages?limit=10'),
            'discordapp.com/api/v9 rewrite'
        );

        $this->assertSame(
            'https://cdn.veiled.lol/avatars/123/abc.png?size=256',
            DiscordPhpCompat::rewriteUrl('https://cdn.discordapp.com/avatars/123/abc.png?size=256'),
            'cdn.discordapp.com rewrite'
        );

        $this->assertSame(
            'wss://gateway.veiled.lol/?v=10&encoding=json&compress=zlib-stream',
            DiscordPhpCompat::rewriteUrl('wss://gateway.discord.gg/?v=10&encoding=json&compress=zlib-stream'),
            'gateway.discord.gg rewrite'
        );

        $this->assertSame(
            'https://example.org/untouched',
            DiscordPhpCompat::rewriteUrl('https://example.org/untouched'),
            'Non-Discord URLs must remain untouched'
        );

        $opts = DiscordPhpCompat::discordPhpOptions('my-token');
        $this->assertSame(DiscordPhpCompat::DEFAULT_API_BASE, $opts['base_url'], 'discordPhpOptions base_url');
        $this->assertSame(DiscordPhpCompat::DEFAULT_GATEWAY_URL, $opts['gateway_url'], 'discordPhpOptions gateway_url');
        $this->assertSame(DiscordPhpCompat::DEFAULT_CDN_BASE, $opts['cdn_url'], 'discordPhpOptions cdn_url');
    }

    private function testLiveLoopbackRestV10And429Backoff(): void
    {
        $port = $this->findFreePort();
        $router = __DIR__ . '/mock_server.php';
        $cmd = [PHP_BINARY, '-S', "127.0.0.1:{$port}", $router];

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($cmd, $descriptors, $pipes);
        $this->assertTrue(is_resource($proc), 'Failed to start local php -S mock server');

        try {
            $this->waitForServer($port);

            $sleepLog = [];
            $client = new RestClient(
                token: 'test-bot-token',
                apiBase: "http://127.0.0.1:{$port}/api/v10",
                timeoutSeconds: 5,
                maxRetries: 3,
                sleepHandler: static function (float $seconds) use (&$sleepLog): void {
                    $sleepLog[] = $seconds;
                }
            );

            $me = $client->getCurrentUser();
            $this->assertSame('veiled-php-bot', $me['username'], 'GET /users/@me username');
            $this->assertSame('Bot test-bot-token', $me['auth_echo'], 'Authorization header');
            $this->assertTrue(str_contains((string) $me['ua_echo'], 'VeiledPHP'), 'User-Agent header');

            $patchedMe = $client->modifyCurrentUser(['username' => 'renamed-bot']);
            $this->assertSame('renamed-bot', $patchedMe['username'], 'PATCH /users/@me');

            $msg = $client->createMessage('200', ['content' => 'hello']);
            $this->assertSame('300', $msg['id'], 'POST message');
            $edited = $client->editMessage('200', '300', ['content' => 'edited']);
            $this->assertSame('edited', $edited['content'], 'PATCH message');
            $delResp = $client->request('DELETE', '/channels/200/messages/300', null, [], 'spam & abuse / test');
            $this->assertSame(
                rawurlencode('spam & abuse / test'),
                $delResp['audit_reason_raw'] ?? '',
                'X-Audit-Log-Reason must be RFC3986 URL-encoded'
            );

            $pollMsg = $client->createPoll('200', ['question' => ['text' => 'Tea or Coffee?']]);
            $this->assertSame('Tea or Coffee?', $pollMsg['poll']['question']['text'] ?? null, 'Create poll');
            $voters = $client->getPollAnswerVoters('200', '300', 1);
            $this->assertSame('voter', $voters['users'][0]['username'] ?? null, 'Get poll voters');
            $ended = $client->endPoll('200', '300');
            $this->assertTrue(($ended['poll']['results']['is_finalized'] ?? false) === true, 'End poll');

            $cmds = $client->bulkOverwriteGlobalApplicationCommands('100', [['name' => 'ping', 'description' => 'Ping']]);
            $this->assertSame('ping', $cmds[0]['name'] ?? null, 'Bulk overwrite commands');
            $perms = $client->editApplicationCommandPermissions('100', '500', '600', [['id' => '1', 'type' => 1, 'permission' => true]], 'oauth2-bearer-xyz');
            $this->assertSame('Bearer oauth2-bearer-xyz', $perms['auth_echo'] ?? null, 'Permissions v2 Bearer token');

            $joined = $client->addGuildMember('500', '700', 'oauth-join-token');
            $this->assertSame('oauth-join-token', $joined['access_token_received'] ?? null, 'guilds.join');
            $flagged = $client->setGuildMemberFlags('500', '700', 1 << 2, 'flag update');
            $this->assertSame(4, $flagged['flags'] ?? null, 'Member flags update');
            $bulkBan = $client->bulkGuildBan('500', ['701', '702'], 3600, 'raid cleanup');
            $this->assertSame(['701', '702'], $bulkBan['banned_users'] ?? null, 'Bulk ban');
            $pruned = $client->beginGuildPrune('500', 7, true, [], 'inactive prune');
            $this->assertSame(3, $pruned['pruned'] ?? null, 'Guild prune');

            $sb = $client->createGuildSoundboardSound('500', 'airhorn', 'data:audio/ogg;base64,T2dnUw==', 0.75);
            $this->assertSame(0.75, $sb['volume'] ?? null, 'Soundboard create float volume');
            $sbMod = $client->modifyGuildSoundboardSound('500', '800', ['volume' => 0.42]);
            $this->assertSame(0.42, $sbMod['volume'] ?? null, 'Soundboard patch float volume');
            $client->sendSoundboardSound('200', '800', '500');
            $client->deleteGuildSoundboardSound('500', '800');

            $am = $client->createAutoModerationRule('500', ['name' => 'No Spam']);
            $this->assertSame('900', $am['id'] ?? null, 'AutoMod create');
            $amGet = $client->getAutoModerationRule('500', '900');
            $this->assertSame('No Spam', $amGet['name'] ?? null, 'AutoMod get');
            $amPatch = $client->modifyAutoModerationRule('500', '900', ['enabled' => true]);
            $this->assertTrue(($amPatch['enabled'] ?? false) === true, 'AutoMod patch');
            $client->deleteAutoModerationRule('500', '900');

            $audit = $client->getGuildAuditLog('500', ['limit' => 5]);
            $this->assertSame('1001', $audit['audit_log_entries'][0]['id'] ?? null, 'Audit logs');

            $stage = $client->createStageInstance(['channel_id' => '201', 'topic' => 'Town Hall']);
            $this->assertSame('Town Hall', $stage['topic'] ?? null, 'Stage create');
            $stageGet = $client->getStageInstance('201');
            $this->assertSame('1100', $stageGet['id'] ?? null, 'Stage get');
            $stageMod = $client->modifyStageInstance('201', ['topic' => 'Updated Topic']);
            $this->assertSame('Updated Topic', $stageMod['topic'] ?? null, 'Stage patch');
            $client->deleteStageInstance('201');

            $wh = $client->createWebhook('200', ['name' => 'Notifier']);
            $this->assertSame('1200', $wh['id'] ?? null, 'Webhook create');
            $whExec = $client->executeWebhook('1200', 'wh-secret', ['content' => 'webhook hello'], ['wait' => true]);
            $this->assertSame('webhook hello', $whExec['content'] ?? null, 'Webhook execute');
            $this->assertSame('', $whExec['auth_echo'] ?? null, 'Webhook execute omits Bot auth');
            $client->deleteWebhook('1200', 'wh-secret');

            $rcPut = $client->updateApplicationRoleConnectionMetadataRecords('100', [
                ['type' => 2, 'key' => 'level', 'name' => 'Level', 'description' => 'Player level'],
            ]);
            $this->assertSame('level', $rcPut[0]['key'] ?? null, 'Role connections PUT');
            $rcGet = $client->getApplicationRoleConnectionMetadataRecords('100');
            $this->assertSame('level', $rcGet[0]['key'] ?? null, 'Role connections GET');

            $ent = $client->createTestEntitlement('100', 'sku_1', '700', 2);
            $this->assertSame('1300', $ent['id'] ?? null, 'Create test entitlement');
            $client->deleteTestEntitlement('100', '1300');

            $rl = $client->request('GET', '/ratelimit-test');
            $this->assertTrue(($rl['ok'] ?? false) === true, '429 retry must eventually succeed');
            $this->assertSame(2, $rl['attempts'] ?? 0, 'Server must receive 2 attempts');
            $this->assertSame(1, count($sleepLog), 'Client must sleep once on 429');
            $this->assertSame(0.05, $sleepLog[0], 'Client must honor 0.05s Retry-After');
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_terminate($proc);
            proc_close($proc);
        }
    }

    private function findFreePort(): int
    {
        $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($sock === false) {
            throw new RuntimeException("Failed to allocate loopback port: {$errstr}");
        }
        $name = stream_socket_get_name($sock, false);
        fclose($sock);
        if (!is_string($name) || !str_contains($name, ':')) {
            throw new RuntimeException('Unable to parse allocated socket port');
        }
        return (int) substr($name, strrpos($name, ':') + 1);
    }

    private function waitForServer(int $port): void
    {
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if (is_resource($fp)) {
                fclose($fp);
                return;
            }
            usleep(50_000);
        }
        throw new RuntimeException("Mock PHP server on port {$port} did not become ready in time");
    }
}

exit((new ConformanceTest())->run());
