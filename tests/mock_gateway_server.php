<?php

declare(strict_types=1);

const WS_GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

$server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "Failed to bind loopback gateway socket: {$errstr}\n");
    exit(1);
}

$name = stream_socket_get_name($server, false);
$port = (int) substr((string) $name, strrpos((string) $name, ':') + 1);
fwrite(STDOUT, "PORT:{$port}\n");
fflush(STDOUT);

$client = @stream_socket_accept($server, 10);
if ($client === false) {
    fclose($server);
    fwrite(STDERR, "Timed out waiting for gateway client\n");
    exit(1);
}

stream_set_blocking($client, true);
stream_set_timeout($client, 10);

$req = '';
while (!str_contains($req, "\r\n\r\n")) {
    $line = fgets($client, 8192);
    if ($line === false) {
        fclose($client);
        fclose($server);
        exit(1);
    }
    $req .= $line;
}

if (!preg_match('/^Sec-WebSocket-Key:\s*(\S+)/im', $req, $m)) {
    fclose($client);
    fclose($server);
    exit(1);
}

$accept = base64_encode(sha1($m[1] . WS_GUID, true));
$upgrade = "HTTP/1.1 101 Switching Protocols\r\n"
    . "Upgrade: websocket\r\n"
    . "Connection: Upgrade\r\n"
    . "Sec-WebSocket-Accept: {$accept}\r\n\r\n";
fwrite($client, $upgrade);

$deflater = deflate_init(ZLIB_ENCODING_DEFLATE);
if ($deflater === false) {
    fclose($client);
    fclose($server);
    exit(1);
}

$writeFrame = static function ($sock, int $opcode, string $payload): void {
    $len = strlen($payload);
    $hdr = chr(0x80 | ($opcode & 0x0F));
    if ($len <= 125) {
        $hdr .= chr($len);
    } elseif ($len <= 65535) {
        $hdr .= chr(126) . pack('n', $len);
    } else {
        $hdr .= chr(127) . pack('J', $len);
    }
    fwrite($sock, $hdr . $payload);
};

$sendZlibJson = static function ($sock, $deflater, array $payload) use ($writeFrame): void {
    $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $compressed = deflate_add($deflater, $json, ZLIB_SYNC_FLUSH);
    if (!is_string($compressed)) {
        throw new RuntimeException('deflate_add failed');
    }
    $writeFrame($sock, 0x2, $compressed);
};

$readExact = static function ($sock, int $len): ?string {
    $buf = '';
    while (strlen($buf) < $len) {
        $chunk = fread($sock, $len - strlen($buf));
        if ($chunk === false || $chunk === '') {
            if (feof($sock)) {
                return null;
            }
            continue;
        }
        $buf .= $chunk;
    }
    return $buf;
};

$readFrame = static function ($sock) use ($readExact): ?array {
    $hdr = $readExact($sock, 2);
    if ($hdr === null) {
        return null;
    }
    $opcode = ord($hdr[0]) & 0x0F;
    $masked = (ord($hdr[1]) & 0x80) !== 0;
    $len = ord($hdr[1]) & 0x7F;
    if ($len === 126) {
        $ext = $readExact($sock, 2);
        if ($ext === null) {
            return null;
        }
        $len = unpack('n', $ext)[1];
    } elseif ($len === 127) {
        $ext = $readExact($sock, 8);
        if ($ext === null) {
            return null;
        }
        $len = unpack('J', $ext)[1];
    }
    $mask = $masked ? $readExact($sock, 4) : '';
    $data = $len > 0 ? $readExact($sock, $len) : '';
    if ($data === null) {
        return null;
    }
    if ($masked && $mask !== null && $len > 0) {
        for ($i = 0; $i < $len; $i++) {
            $data[$i] = $data[$i] ^ $mask[$i & 3];
        }
    }
    return ['opcode' => $opcode, 'payload' => $data];
};

$sendZlibJson($client, $deflater, [
    'op' => 10,
    'd' => ['heartbeat_interval' => 45000],
]);

$received = [];
$identFrame = $readFrame($client);
if ($identFrame !== null && $identFrame['opcode'] === 0x1) {
    $received[] = json_decode($identFrame['payload'], true, 512, JSON_THROW_ON_ERROR);
}

$sendZlibJson($client, $deflater, [
    'op' => 0,
    's' => 1,
    't' => 'READY',
    'd' => [
        'v' => 10,
        'session_id' => 'sess-php-live-1',
        'resume_gateway_url' => 'wss://gateway.veiled.lol',
    ],
]);

$hbFrame = $readFrame($client);
if ($hbFrame !== null && $hbFrame['opcode'] === 0x1) {
    $received[] = json_decode($hbFrame['payload'], true, 512, JSON_THROW_ON_ERROR);
}

$sendZlibJson($client, $deflater, ['op' => 11]);
$writeFrame($client, 0x8, pack('n', 1000));
$closeReply = $readFrame($client);

$summary = [
    'received' => $received,
    'close_opcode' => $closeReply['opcode'] ?? null,
];
fwrite(STDOUT, 'RESULT:' . json_encode($summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
fflush(STDOUT);

fclose($client);
fclose($server);
