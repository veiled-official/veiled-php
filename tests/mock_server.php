<?php

declare(strict_types=1);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($uri, PHP_URL_PATH) ?: '/';
$query = [];
parse_str(parse_url($uri, PHP_URL_QUERY) ?: '', $query);

$rawBody = file_get_contents('php://input') ?: '';
$jsonBody = $rawBody !== '' ? json_decode($rawBody, true) : null;

$headers = [];
foreach ($_SERVER as $key => $value) {
    if (str_starts_with($key, 'HTTP_')) {
        $headerName = strtolower(str_replace('_', '-', substr($key, 5)));
        $headers[$headerName] = (string) $value;
    }
}
if (isset($_SERVER['CONTENT_TYPE'])) {
    $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
}

$respond = static function (int $status, mixed $payload = null, array $extraHeaders = []): void {
    http_response_code($status);
    foreach ($extraHeaders as $k => $v) {
        header("{$k}: {$v}");
    }
    if ($status === 204 || $payload === null) {
        return;
    }
    header('Content-Type: application/json');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
};

if ($path === '/health') {
    $respond(200, ['ok' => true]);
    return;
}

if (str_contains($path, '99999999999999999999999999999')) {
    $respond(400, [
        'code' => 50035,
        'message' => 'Invalid Form Body: snowflake exceeds uint64 range',
    ]);
    return;
}

if ($path === '/api/v10/ratelimit-test') {
    $stateFile = sys_get_temp_dir() . '/veiled_php_rl_' . getmypid() . '.cnt';
    $hits = file_exists($stateFile) ? (int) file_get_contents($stateFile) : 0;
    $hits++;
    file_put_contents($stateFile, (string) $hits);
    if ($hits === 1) {
        $respond(429, ['message' => 'You are being rate limited.', 'retry_after' => 0.05, 'global' => false], [
            'Retry-After' => '0.05',
        ]);
        return;
    }
    @unlink($stateFile);
    $respond(200, ['ok' => true, 'attempts' => $hits]);
    return;
}

if ($method === 'GET' && $path === '/api/v10/users/@me') {
    $respond(200, [
        'id' => '100000000000000001',
        'username' => 'veiled-php-bot',
        'bot' => true,
        'auth_echo' => $headers['authorization'] ?? '',
        'ua_echo' => $headers['user-agent'] ?? '',
    ]);
    return;
}

if ($method === 'PATCH' && $path === '/api/v10/users/@me') {
    $respond(200, [
        'id' => '100000000000000001',
        'username' => $jsonBody['username'] ?? 'veiled-php-bot',
        'avatar' => $jsonBody['avatar'] ?? null,
    ]);
    return;
}

if ($method === 'POST' && $path === '/api/v10/channels/200/messages') {
    $contentType = $headers['content-type'] ?? '';
    if (str_starts_with(strtolower($contentType), 'multipart/form-data')) {
        $payload = isset($_POST['payload_json']) && is_string($_POST['payload_json'])
            ? json_decode($_POST['payload_json'], true)
            : [];
        $attachments = [];
        if (isset($_FILES['files']['name']) && is_array($_FILES['files']['name'])) {
            foreach ($_FILES['files']['name'] as $idx => $name) {
                $tmp = $_FILES['files']['tmp_name'][$idx] ?? '';
                $attachments[] = [
                    'filename' => (string) $name,
                    'content_type' => (string) ($_FILES['files']['type'][$idx] ?? ''),
                    'content_echo' => ($tmp !== '' && is_file($tmp)) ? (file_get_contents($tmp) ?: '') : '',
                ];
            }
        }
        $respond(200, [
            'id' => '301',
            'channel_id' => '200',
            'content' => is_array($payload) ? ($payload['content'] ?? '') : '',
            'content_type_echo' => $contentType,
            'attachments' => $attachments,
        ]);
        return;
    }

    $respond(200, [
        'id' => '300',
        'channel_id' => '200',
        'content' => $jsonBody['content'] ?? '',
        'poll' => $jsonBody['poll'] ?? null,
    ]);
    return;
}

if ($method === 'PATCH' && $path === '/api/v10/channels/200/messages/300') {
    $respond(200, [
        'id' => '300',
        'channel_id' => '200',
        'content' => $jsonBody['content'] ?? '',
    ]);
    return;
}

if ($method === 'DELETE' && $path === '/api/v10/channels/200/messages/300') {
    $respond(200, [
        'deleted' => true,
        'audit_reason_raw' => $headers['x-audit-log-reason'] ?? '',
    ]);
    return;
}

if ($method === 'GET' && $path === '/api/v10/channels/200/polls/300/answers/1') {
    $respond(200, ['users' => [['id' => '400', 'username' => 'voter']]]);
    return;
}

if ($method === 'POST' && $path === '/api/v10/channels/200/polls/300/expire') {
    $respond(200, ['id' => '300', 'poll' => ['results' => ['is_finalized' => true]]]);
    return;
}

if ($method === 'PUT' && $path === '/api/v10/applications/100/commands') {
    $respond(200, $jsonBody ?? []);
    return;
}

if ($method === 'PUT' && $path === '/api/v10/applications/100/guilds/500/commands/600/permissions') {
    $respond(200, [
        'id' => '600',
        'auth_echo' => $headers['authorization'] ?? '',
        'permissions' => $jsonBody['permissions'] ?? [],
    ]);
    return;
}

if ($method === 'PUT' && $path === '/api/v10/guilds/500/members/700') {
    $respond(201, [
        'user' => ['id' => '700'],
        'access_token_received' => $jsonBody['access_token'] ?? '',
    ]);
    return;
}

if ($method === 'PATCH' && $path === '/api/v10/guilds/500/members/700') {
    $respond(200, [
        'user' => ['id' => '700'],
        'flags' => $jsonBody['flags'] ?? 0,
        'audit_reason_raw' => $headers['x-audit-log-reason'] ?? '',
    ]);
    return;
}

if ($method === 'POST' && $path === '/api/v10/guilds/500/bulk-ban') {
    $respond(200, [
        'banned_users' => $jsonBody['user_ids'] ?? [],
        'failed_users' => [],
    ]);
    return;
}

if ($method === 'POST' && $path === '/api/v10/guilds/500/prune') {
    $respond(200, ['pruned' => 3]);
    return;
}

if ($method === 'POST' && $path === '/api/v10/guilds/500/soundboard-sounds') {
    $respond(200, [
        'sound_id' => '800',
        'name' => $jsonBody['name'] ?? '',
        'volume' => $jsonBody['volume'] ?? 1.0,
    ]);
    return;
}

if ($method === 'PATCH' && $path === '/api/v10/guilds/500/soundboard-sounds/800') {
    $respond(200, [
        'sound_id' => '800',
        'volume' => $jsonBody['volume'] ?? 1.0,
    ]);
    return;
}

if ($method === 'DELETE' && $path === '/api/v10/guilds/500/soundboard-sounds/800') {
    $respond(204);
    return;
}

if ($method === 'POST' && $path === '/api/v10/channels/200/send-soundboard-sound') {
    $respond(204);
    return;
}

if ($method === 'POST' && $path === '/api/v10/guilds/500/auto-moderation/rules') {
    $respond(200, ['id' => '900', 'name' => $jsonBody['name'] ?? '']);
    return;
}

if ($method === 'GET' && $path === '/api/v10/guilds/500/auto-moderation/rules/900') {
    $respond(200, ['id' => '900', 'name' => 'No Spam']);
    return;
}

if ($method === 'PATCH' && $path === '/api/v10/guilds/500/auto-moderation/rules/900') {
    $respond(200, ['id' => '900', 'enabled' => $jsonBody['enabled'] ?? false]);
    return;
}

if ($method === 'DELETE' && $path === '/api/v10/guilds/500/auto-moderation/rules/900') {
    $respond(204);
    return;
}

if ($method === 'GET' && $path === '/api/v10/guilds/500/audit-logs') {
    $respond(200, ['audit_log_entries' => [['id' => '1001', 'action_type' => 20]]]);
    return;
}

if ($method === 'POST' && $path === '/api/v10/stage-instances') {
    $respond(200, ['id' => '1100', 'channel_id' => $jsonBody['channel_id'] ?? '', 'topic' => $jsonBody['topic'] ?? '']);
    return;
}

if ($method === 'GET' && $path === '/api/v10/stage-instances/201') {
    $respond(200, ['id' => '1100', 'channel_id' => '201', 'topic' => 'Town Hall']);
    return;
}

if ($method === 'PATCH' && $path === '/api/v10/stage-instances/201') {
    $respond(200, ['id' => '1100', 'channel_id' => '201', 'topic' => $jsonBody['topic'] ?? '']);
    return;
}

if ($method === 'DELETE' && $path === '/api/v10/stage-instances/201') {
    $respond(204);
    return;
}

if ($method === 'POST' && $path === '/api/v10/channels/200/webhooks') {
    $respond(200, ['id' => '1200', 'token' => 'wh-secret', 'name' => $jsonBody['name'] ?? '']);
    return;
}

if ($method === 'POST' && $path === '/api/v10/webhooks/1200/wh-secret') {
    $respond(200, ['id' => '1201', 'content' => $jsonBody['content'] ?? '', 'auth_echo' => $headers['authorization'] ?? '']);
    return;
}

if ($method === 'DELETE' && $path === '/api/v10/webhooks/1200/wh-secret') {
    $respond(204);
    return;
}

if ($method === 'PUT' && $path === '/api/v10/applications/100/role-connections/metadata') {
    $respond(200, $jsonBody ?? []);
    return;
}

if ($method === 'GET' && $path === '/api/v10/applications/100/role-connections/metadata') {
    $respond(200, [['type' => 2, 'key' => 'level', 'name' => 'Level', 'description' => 'Player level']]);
    return;
}

if ($method === 'POST' && $path === '/api/v10/applications/100/entitlements') {
    $respond(200, [
        'id' => '1300',
        'sku_id' => $jsonBody['sku_id'] ?? '',
        'owner_id' => $jsonBody['owner_id'] ?? '',
        'owner_type' => $jsonBody['owner_type'] ?? 0,
    ]);
    return;
}

if ($method === 'DELETE' && $path === '/api/v10/applications/100/entitlements/1300') {
    $respond(204);
    return;
}

$respond(404, ['message' => "Unhandled mock route: {$method} {$path}"]);
