<?php

declare(strict_types=1);

namespace Veiled;

use InflateContext;
use JsonException;
use RuntimeException;

final class GatewayClient
{
    public const DEFAULT_GATEWAY_URL = 'wss://gateway.veiled.lol/?v=10&encoding=json&compress=zlib-stream';
    public const ZLIB_SUFFIX = "\x00\x00\xff\xff";
    private const WS_GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    public const OP_DISPATCH = 0;
    public const OP_HEARTBEAT = 1;
    public const OP_IDENTIFY = 2;
    public const OP_PRESENCE_UPDATE = 3;
    public const OP_VOICE_STATE_UPDATE = 4;
    public const OP_RESUME = 6;
    public const OP_RECONNECT = 7;
    public const OP_REQUEST_GUILD_MEMBERS = 8;
    public const OP_INVALID_SESSION = 9;
    public const OP_HELLO = 10;
    public const OP_HEARTBEAT_ACK = 11;

    public const INTENT_GUILDS = 1 << 0;
    public const INTENT_GUILD_MEMBERS = 1 << 1;
    public const INTENT_GUILD_MODERATION = 1 << 2;
    public const INTENT_GUILD_EXPRESSIONS = 1 << 3;
    public const INTENT_GUILD_VOICE_STATES = 1 << 7;
    public const INTENT_GUILD_MESSAGES = 1 << 9;
    public const INTENT_GUILD_MESSAGE_REACTIONS = 1 << 10;
    public const INTENT_DIRECT_MESSAGES = 1 << 12;
    public const INTENT_MESSAGE_CONTENT = 1 << 15;
    public const INTENT_AUTO_MODERATION_CONFIGURATION = 1 << 20;
    public const INTENT_AUTO_MODERATION_EXECUTION = 1 << 21;
    public const INTENT_GUILD_MESSAGE_POLLS = 1 << 24;

    private string $token;
    private int $intents;
    private string $gatewayUrl;

    private ?array $shard;

    private $socket = null;

    private ?InflateContext $inflater = null;
    private string $zlibBuffer = '';

    private ?int $sequence = null;
    private ?string $sessionId = null;
    private ?string $resumeGatewayUrl = null;
    private float $heartbeatIntervalSec = 41.25;
    private float $lastHeartbeatSent = 0.0;
    private bool $heartbeatAcked = true;
    private bool $running = false;

    private array $dispatchListeners = [];

    public function __construct(
        string $token,
        int $intents = self::INTENT_GUILDS | self::INTENT_GUILD_MESSAGES,
        string $gatewayUrl = self::DEFAULT_GATEWAY_URL,
        ?array $shard = null
    ) {
        $this->token = str_starts_with($token, 'Bot ') ? substr($token, 4) : $token;
        $this->intents = $intents;
        $this->gatewayUrl = $gatewayUrl;
        $this->shard = $shard;
        $this->resetInflater();
    }

    public function restoreSession(string $sessionId, int $sequence): void
    {
        if ($this->socket !== null || $sessionId === '' || $sequence < 0) {
            throw new RuntimeException('Restore a valid session before connecting');
        }
        $this->sessionId = $sessionId;
        $this->sequence = $sequence;
    }
    public function onDispatch(callable $listener): void
    {
        $this->dispatchListeners[] = $listener;
    }

    public function resetInflater(): void
    {
        $ctx = inflate_init(ZLIB_ENCODING_DEFLATE);
        if ($ctx === false) {
            throw new RuntimeException('Failed to initialize zlib inflate context');
        }
        $this->inflater = $ctx;
        $this->zlibBuffer = '';
    }

    public function inflateChunk(string $chunk): ?string
    {
        if ($this->inflater === null) {
            $this->resetInflater();
        }

        $this->zlibBuffer .= $chunk;
        if (strlen($this->zlibBuffer) < 4 || !str_ends_with($this->zlibBuffer, self::ZLIB_SUFFIX)) {
            return null;
        }

        $compressed = $this->zlibBuffer;
        $this->zlibBuffer = '';

        $inflater = $this->inflater;
        $inflated = inflate_add($inflater, $compressed, ZLIB_SYNC_FLUSH);
        if ($inflated === false) {
            throw new RuntimeException('Failed to inflate zlib-stream gateway payload');
        }

        return $inflated;
    }

    public function connect(?string $overrideUrl = null, int $timeoutSeconds = 15): void
    {
        $this->disconnect();
        $this->resetInflater();

        $targetUrl = $overrideUrl ?? $this->gatewayUrl;
        $parts = parse_url($targetUrl);
        if (!is_array($parts) || !isset($parts['host'])) {
            throw new RuntimeException('Invalid Gateway URL: ' . $targetUrl);
        }

        $scheme = strtolower($parts['scheme'] ?? 'wss');
        $isTls = $scheme === 'wss' || $scheme === 'https';
        $host = $parts['host'];
        $port = $parts['port'] ?? ($isTls ? 443 : 80);
        $path = ($parts['path'] ?? '/') === '' ? '/' : ($parts['path'] ?? '/');
        if (isset($parts['query']) && $parts['query'] !== '') {
            $path .= '?' . $parts['query'];
        }

        $transport = ($isTls ? 'tls://' : 'tcp://') . $host . ':' . $port;
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'SNI_enabled' => true,
                'peer_name' => $host,
            ],
        ]);

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            $transport,
            $errno,
            $errstr,
            $timeoutSeconds,
            STREAM_CLIENT_CONNECT,
            $context
        );

        if ($socket === false) {
            throw new RuntimeException("Gateway socket connection failed ({$errno}): {$errstr}");
        }

        stream_set_blocking($socket, true);
        stream_set_timeout($socket, $timeoutSeconds);

        $wsKey = base64_encode(random_bytes(16));
        $hostHeader = ($port === 80 && !$isTls) || ($port === 443 && $isTls) ? $host : "{$host}:{$port}";
        $handshake = "GET {$path} HTTP/1.1\r\n"
            . "Host: {$hostHeader}\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$wsKey}\r\n"
            . "Sec-WebSocket-Version: 13\r\n"
            . "User-Agent: " . RestClient::DEFAULT_USER_AGENT . "\r\n\r\n";

        $this->writeAll($socket, $handshake);

        $responseHeaders = '';
        while (!str_contains($responseHeaders, "\r\n\r\n")) {
            $line = fgets($socket, 8192);
            if ($line === false) {
                fclose($socket);
                throw new RuntimeException('Gateway closed connection during WebSocket handshake');
            }
            $responseHeaders .= $line;
        }

        if (!preg_match('#^HTTP/1\.1\s+101\b#i', $responseHeaders)) {
            fclose($socket);
            throw new RuntimeException('Gateway WebSocket upgrade rejected: ' . strtok($responseHeaders, "\r\n"));
        }

        $expectedAccept = base64_encode(sha1($wsKey . self::WS_GUID, true));
        if (!preg_match('/^Sec-WebSocket-Accept:\s*(\S+)/im', $responseHeaders, $m) || $m[1] !== $expectedAccept) {
            fclose($socket);
            throw new RuntimeException('Gateway WebSocket Sec-WebSocket-Accept mismatch');
        }

        $this->socket = $socket;
        $this->heartbeatAcked = true;
        $this->lastHeartbeatSent = microtime(true);
    }

    public function run(): void
    {
        if ($this->socket === null) {
            $this->connect();
        }

        $this->running = true;
        while ($this->running && $this->socket !== null) {
            $now = microtime(true);
            if ($this->heartbeatIntervalSec > 0 && ($now - $this->lastHeartbeatSent) >= $this->heartbeatIntervalSec) {
                if (!$this->heartbeatAcked) {
                    $this->reconnect(true);
                    continue;
                }
                $this->sendHeartbeat();
            }

            $read = [$this->socket];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 0, 250_000);
            if ($ready === false || $ready === 0) {
                continue;
            }

            $frame = $this->readFrame();
            if ($frame === null) {
                break;
            }

            $opcode = $frame['opcode'];
            $payload = $frame['payload'];

            if ($opcode === 0x8) {
                $this->sendRawFrame(0x8, '');
                break;
            }
            if ($opcode === 0x9) {
                $this->sendRawFrame(0xA, $payload);
                continue;
            }
            if ($opcode === 0xA) {
                continue;
            }

            if ($opcode === 0x2) {
                $jsonText = $this->inflateChunk($payload);
                if ($jsonText === null) {
                    continue;
                }
            } elseif ($opcode === 0x1) {
                $jsonText = $payload;
            } else {
                continue;
            }

            $this->handlePayload($jsonText);
        }
    }

    public function stop(): void
    {
        $this->running = false;
        $this->disconnect();
    }

    public function closeForResume(): void
    {
        if ($this->socket !== null) {
            $this->sendRawFrame(0x8, pack('n', 4000));
        }
        $this->stop();
    }
    public function disconnect(): void
    {
        if (is_resource($this->socket)) {
            @fclose($this->socket);
        }
        $this->socket = null;
    }

    public function sendGatewayPayload(int $op, mixed $d): void
    {
        try {
            $json = json_encode(['op' => $op, 'd' => $d], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $e) {
            throw new RuntimeException('Failed to encode Gateway payload: ' . $e->getMessage(), 0, $e);
        }
        $this->sendRawFrame(0x1, $json);
    }

    public function sendHeartbeat(): void
    {
        $this->heartbeatAcked = false;
        $this->lastHeartbeatSent = microtime(true);
        $this->sendGatewayPayload(self::OP_HEARTBEAT, $this->sequence);
    }

    public function sendIdentify(): void
    {
        $data = [
            'token' => $this->token,
            'intents' => $this->intents,
            'properties' => [
                'os' => PHP_OS_FAMILY,
                'browser' => 'veiled-php',
                'device' => 'veiled-php',
            ],
        ];
        if ($this->shard !== null) {
            $data['shard'] = $this->shard;
        }
        $this->sendGatewayPayload(self::OP_IDENTIFY, $data);
    }

    public function sendResume(): void
    {
        if ($this->sessionId === null) {
            $this->sendIdentify();
            return;
        }
        $this->sendGatewayPayload(self::OP_RESUME, [
            'token' => $this->token,
            'session_id' => $this->sessionId,
            'seq' => $this->sequence,
        ]);
    }

    public function updateVoiceState(
        string $guildId,
        ?string $channelId,
        bool $selfMute = false,
        bool $selfDeaf = false
    ): void {
        $this->sendGatewayPayload(self::OP_VOICE_STATE_UPDATE, [
            'guild_id' => $guildId,
            'channel_id' => $channelId,
            'self_mute' => $selfMute,
            'self_deaf' => $selfDeaf,
        ]);
    }

    public function requestGuildMembers(
        string $guildId,
        string $query = '',
        int $limit = 0,
        bool $presences = false,
        ?array $userIds = null,
        ?string $nonce = null
    ): void {
        $data = [
            'guild_id' => $guildId,
            'limit' => $limit,
            'presences' => $presences,
        ];
        if ($userIds !== null) {
            $data['user_ids'] = $userIds;
        } else {
            $data['query'] = $query;
        }
        if ($nonce !== null) {
            $data['nonce'] = $nonce;
        }
        $this->sendGatewayPayload(self::OP_REQUEST_GUILD_MEMBERS, $data);
    }

    private function handlePayload(string $jsonText): void
    {
        try {
            $packet = json_decode($jsonText, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return;
        }

        if (!is_array($packet)) {
            return;
        }

        if (isset($packet['s']) && is_int($packet['s'])) {
            $this->sequence = $packet['s'];
        }

        $op = (int) ($packet['op'] ?? -1);
        $d = $packet['d'] ?? null;
        $t = isset($packet['t']) && is_string($packet['t']) ? $packet['t'] : null;

        switch ($op) {
            case self::OP_HELLO:
                if (is_array($d) && isset($d['heartbeat_interval']) && is_numeric($d['heartbeat_interval'])) {
                    $this->heartbeatIntervalSec = max(1.0, ((float) $d['heartbeat_interval']) / 1000.0);
                }
                $this->lastHeartbeatSent = microtime(true);
                $this->heartbeatAcked = true;
                if ($this->sessionId !== null && $this->sequence !== null) {
                    $this->sendResume();
                } else {
                    $this->sendIdentify();
                }
                break;

            case self::OP_HEARTBEAT:
                $this->sendHeartbeat();
                break;

            case self::OP_HEARTBEAT_ACK:
                $this->heartbeatAcked = true;
                break;

            case self::OP_RECONNECT:
                $this->reconnect(true);
                break;

            case self::OP_INVALID_SESSION:
                $resumable = is_bool($d) && $d;
                if (!$resumable) {
                    $this->sessionId = null;
                    $this->sequence = null;
                }
                $this->reconnect($resumable);
                break;

            case self::OP_DISPATCH:
                if ($t === 'READY' && is_array($d)) {
                    if (isset($d['session_id']) && is_string($d['session_id'])) {
                        $this->sessionId = $d['session_id'];
                    }
                    if (isset($d['resume_gateway_url']) && is_string($d['resume_gateway_url'])) {
                        $this->resumeGatewayUrl = rtrim($d['resume_gateway_url'], '/') . '/?v=10&encoding=json&compress=zlib-stream';
                    }
                }
                if ($t !== null && is_array($d)) {
                    foreach ($this->dispatchListeners as $listener) {
                        $listener($t, $d);
                    }
                }
                break;
        }
    }

    private function reconnect(bool $resume): void
    {
        $url = ($resume && $this->resumeGatewayUrl !== null)
            ? $this->resumeGatewayUrl
            : $this->gatewayUrl;
        if (!$resume) {
            $this->sessionId = null;
            $this->sequence = null;
        }
        $this->connect($url);
    }

    private function sendRawFrame(int $opcode, string $payload): void
    {
        if ($this->socket === null) {
            throw new RuntimeException('Cannot send WebSocket frame: not connected');
        }

        $firstByte = 0x80 | ($opcode & 0x0F);
        $length = strlen($payload);
        $maskKey = random_bytes(4);

        $header = chr($firstByte);
        if ($length <= 125) {
            $header .= chr(0x80 | $length);
        } elseif ($length <= 65535) {
            $header .= chr(0x80 | 126) . pack('n', $length);
        } else {
            $header .= chr(0x80 | 127) . pack('J', $length);
        }

        $masked = $payload;
        for ($i = 0; $i < $length; $i++) {
            $masked[$i] = $payload[$i] ^ $maskKey[$i & 3];
        }

        $this->writeAll($this->socket, $header . $maskKey . $masked);
    }

    private function readFrame(): ?array
    {
        if ($this->socket === null) {
            return null;
        }

        $messageOpcode = null;
        $messagePayload = '';

        while (true) {
            $hdr = $this->readExact($this->socket, 2);
            if ($hdr === null) {
                return null;
            }

            $b1 = ord($hdr[0]);
            $b2 = ord($hdr[1]);
            $fin = ($b1 & 0x80) !== 0;
            $opcode = $b1 & 0x0F;
            $masked = ($b2 & 0x80) !== 0;
            $length = $b2 & 0x7F;

            if ($length === 126) {
                $ext = $this->readExact($this->socket, 2);
                if ($ext === null) {
                    return null;
                }

                $unpacked = unpack('n', $ext);
                $length = $unpacked[1];
            } elseif ($length === 127) {
                $ext = $this->readExact($this->socket, 8);
                if ($ext === null) {
                    return null;
                }

                $unpacked = unpack('J', $ext);
                $length = $unpacked[1];
            }

            $maskKey = '';
            if ($masked) {
                $mk = $this->readExact($this->socket, 4);
                if ($mk === null) {
                    return null;
                }
                $maskKey = $mk;
            }

            $data = $length > 0 ? $this->readExact($this->socket, $length) : '';
            if ($data === null) {
                return null;
            }

            if ($masked && $length > 0) {
                for ($i = 0; $i < $length; $i++) {
                    $data[$i] = $data[$i] ^ $maskKey[$i & 3];
                }
            }

            if ($opcode >= 0x8) {
                return ['opcode' => $opcode, 'payload' => $data];
            }

            if ($messageOpcode === null) {
                $messageOpcode = $opcode;
            }
            $messagePayload .= $data;

            if ($fin) {
                return ['opcode' => $messageOpcode, 'payload' => $messagePayload];
            }
        }
    }

    private function readExact($socket, int $length): ?string
    {
        $buffer = '';
        while (strlen($buffer) < $length) {
            $chunk = fread($socket, $length - strlen($buffer));
            if ($chunk === false || $chunk === '') {
                if (feof($socket)) {
                    return null;
                }
                continue;
            }
            $buffer .= $chunk;
        }
        return $buffer;
    }

    private function writeAll($socket, string $data): void
    {
        $total = strlen($data);
        $written = 0;
        while ($written < $total) {
            $n = fwrite($socket, substr($data, $written));
            if ($n === false || $n === 0) {
                throw new RuntimeException('Failed to write to Gateway WebSocket');
            }
            $written += $n;
        }
    }
}
