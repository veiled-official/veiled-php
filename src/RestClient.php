<?php

declare(strict_types=1);

namespace Veiled;

use JsonException;

final class RestClient
{
    public const DEFAULT_API_BASE = 'https://api.veiled.lol/api/v10';
    public const DEFAULT_USER_AGENT = 'VeiledPHP (https://github.com/veiled-official/veiled-php, 1.0.0)';

    private string $apiBase;
    private string $token;
    private string $userAgent;
    private int $timeoutSeconds;
    private int $maxRetries;
    private bool $preferCurl;

    private $sleepHandler;

    public function __construct(
        string $token,
        string $apiBase = self::DEFAULT_API_BASE,
        int $timeoutSeconds = 30,
        int $maxRetries = 5,
        string $userAgent = self::DEFAULT_USER_AGENT,
        ?callable $sleepHandler = null,
        bool $preferCurl = true
    ) {
        $this->token = str_starts_with($token, 'Bot ') || str_starts_with($token, 'Bearer ')
            ? $token
            : 'Bot ' . $token;
        $this->apiBase = rtrim($apiBase, '/');
        $this->timeoutSeconds = max(1, $timeoutSeconds);
        $this->maxRetries = max(0, $maxRetries);
        $this->userAgent = $userAgent;
        $this->sleepHandler = $sleepHandler;
        $this->preferCurl = $preferCurl && function_exists('curl_init');
    }

    public function getApiBase(): string
    {
        return $this->apiBase;
    }

    public function request(
        string $method,
        string $path,
        ?array $jsonBody = null,
        array $query = [],
        ?string $auditReason = null,
        array $extraHeaders = [],
        ?string $authOverride = null,
        array $files = []
    ): ?array {
        $url = $this->apiBase . '/' . ltrim($path, '/');

        $filteredQuery = [];
        foreach ($query as $k => $v) {
            if ($v === null) {
                continue;
            }
            $filteredQuery[$k] = is_bool($v) ? ($v ? 'true' : 'false') : (string) $v;
        }
        if ($filteredQuery !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($filteredQuery, '', '&', PHP_QUERY_RFC3986);
        }

        $headers = [
            'User-Agent' => $this->userAgent,
            'Accept' => 'application/json',
        ];

        $auth = $authOverride ?? $this->token;
        if ($auth !== '') {
            $headers['Authorization'] = $auth;
        }

        if ($auditReason !== null && $auditReason !== '') {
            $headers['X-Audit-Log-Reason'] = rawurlencode($auditReason);
        }

        foreach ($extraHeaders as $name => $value) {
            $headers[$name] = $value;
        }

        $body = '';
        if ($files !== []) {
            $boundary = '----VeiledPHPBoundary' . bin2hex(random_bytes(12));
            $headers['Content-Type'] = 'multipart/form-data; boundary=' . $boundary;
            $body = $this->encodeMultipart($boundary, $jsonBody, $files);
        } elseif ($jsonBody !== null) {
            $headers['Content-Type'] = 'application/json';
            try {
                $body = json_encode($jsonBody, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            } catch (JsonException $e) {
                throw new RestException('Failed to encode JSON request body: ' . $e->getMessage(), 0, null, [], $e);
            }
        }

        $attempt = 0;
        while (true) {
            $response = $this->preferCurl
                ? $this->sendCurl($method, $url, $headers, $body)
                : $this->sendStream($method, $url, $headers, $body);

            $status = $response['status'];
            $respHeaders = $response['headers'];
            $rawBody = $response['body'];

            $decoded = null;
            if ($rawBody !== '') {
                try {
                    $parsed = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
                    if (is_array($parsed)) {
                        $decoded = $parsed;
                    }
                } catch (JsonException) {
                    $decoded = null;
                }
            }

            if ($status === 429 && $attempt < $this->maxRetries) {
                $delaySeconds = $this->extractRetryAfter($respHeaders, $decoded, $attempt);
                $this->sleep($delaySeconds);
                $attempt++;
                continue;
            }

            if ($status >= 200 && $status < 300) {
                return $status === 204 ? null : $decoded;
            }

            $errorMessage = is_array($decoded) && isset($decoded['message']) && is_string($decoded['message'])
                ? $decoded['message']
                : sprintf('HTTP %d %s %s', $status, strtoupper($method), $path);

            throw new RestException($errorMessage, $status, $decoded, $respHeaders);
        }
    }

    private function sendCurl(string $method, string $url, array $headers, string $body): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RestException('Failed to initialize cURL handle');
        }

        $respHeaders = [];
        $headerLines = [];
        foreach ($headers as $k => $v) {
            $headerLines[] = $k . ': ' . $v;
        }

        $options = [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $headerLine) use (&$respHeaders): int {
                $len = strlen($headerLine);
                $colon = strpos($headerLine, ':');
                if ($colon !== false) {
                    $name = strtolower(trim(substr($headerLine, 0, $colon)));
                    $value = trim(substr($headerLine, $colon + 1));
                    $respHeaders[$name] = $value;
                }
                return $len;
            },
        ];

        if ($body !== '' || in_array(strtoupper($method), ['POST', 'PUT', 'PATCH'], true)) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }

        curl_setopt_array($ch, $options);
        $rawBody = curl_exec($ch);
        if ($rawBody === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new RestException('cURL transport error: ' . $err);
        }

        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return [
            'status' => $status,
            'headers' => $respHeaders,
            'body' => is_string($rawBody) ? $rawBody : '',
        ];
    }

    private function sendStream(string $method, string $url, array $headers, string $body): array
    {
        $headerLines = [];
        foreach ($headers as $k => $v) {
            $headerLines[] = $k . ': ' . $v;
        }

        $context = stream_context_create([
            'http' => [
                'method' => strtoupper($method),
                'header' => implode("\r\n", $headerLines),
                'content' => $body,
                'timeout' => $this->timeoutSeconds,
                'ignore_errors' => true,
            ],
        ]);

        $rawBody = @file_get_contents($url, false, $context);
        if ($rawBody === false) {
            $err = error_get_last();
            throw new RestException('HTTP stream transport error: ' . ($err['message'] ?? 'unknown error'));
        }

        $status = 0;
        $respHeaders = [];

        $httpResponseHeader = $http_response_header ?? [];
        foreach ($httpResponseHeader as $idx => $line) {
            if ($idx === 0 && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
                continue;
            }
            $colon = strpos($line, ':');
            if ($colon !== false) {
                $name = strtolower(trim(substr($line, 0, $colon)));
                $value = trim(substr($line, $colon + 1));
                $respHeaders[$name] = $value;
            }
        }

        return [
            'status' => $status,
            'headers' => $respHeaders,
            'body' => $rawBody,
        ];
    }

    private function encodeMultipart(string $boundary, ?array $jsonBody, array $files): string
    {
        $parts = [];
        if ($jsonBody !== null) {
            $json = json_encode($jsonBody, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $parts[] = "--{$boundary}\r\n"
                . "Content-Disposition: form-data; name=\"payload_json\"\r\n"
                . "Content-Type: application/json\r\n\r\n"
                . $json . "\r\n";
        }

        foreach ($files as $idx => $file) {
            $fieldName = $file['name'] !== '' ? $file['name'] : "files[{$idx}]";
            $filename = str_replace(['"', "\r", "\n"], '', $file['filename']);
            $contentType = $file['content_type'] ?? 'application/octet-stream';
            $parts[] = "--{$boundary}\r\n"
                . "Content-Disposition: form-data; name=\"{$fieldName}\"; filename=\"{$filename}\"\r\n"
                . "Content-Type: {$contentType}\r\n\r\n"
                . $file['content'] . "\r\n";
        }

        $parts[] = "--{$boundary}--\r\n";
        return implode('', $parts);
    }

    private function extractRetryAfter(array $respHeaders, ?array $decodedBody, int $attempt): float
    {
        if (isset($decodedBody['retry_after']) && is_numeric($decodedBody['retry_after'])) {
            return max(0.01, (float) $decodedBody['retry_after']);
        }
        if (isset($respHeaders['retry-after']) && is_numeric($respHeaders['retry-after'])) {
            return max(0.01, (float) $respHeaders['retry-after']);
        }
        if (isset($respHeaders['x-ratelimit-reset-after']) && is_numeric($respHeaders['x-ratelimit-reset-after'])) {
            return max(0.01, (float) $respHeaders['x-ratelimit-reset-after']);
        }
        return min(30.0, 0.5 * (2 ** $attempt));
    }

    private function sleep(float $seconds): void
    {
        if ($this->sleepHandler !== null) {
            ($this->sleepHandler)($seconds);
            return;
        }
        usleep((int) round($seconds * 1_000_000));
    }

    public function getGatewayBot(): array
    {
        return $this->request('GET', '/gateway/bot') ?? [];
    }

    public function getCurrentUser(): array
    {
        return $this->request('GET', '/users/@me') ?? [];
    }

    public function modifyCurrentUser(array $payload, ?string $auditReason = null): array
    {
        return $this->request('PATCH', '/users/@me', $payload, [], $auditReason) ?? [];
    }

    public function getUser(string $userId): array
    {
        return $this->request('GET', "/users/{$userId}") ?? [];
    }

    public function getCurrentUserGuilds(array $query = []): array
    {
        return $this->request('GET', '/users/@me/guilds', null, $query) ?? [];
    }

    public function leaveGuild(string $guildId): void
    {
        $this->request('DELETE', "/users/@me/guilds/{$guildId}");
    }

    public function createDm(string $recipientId): array
    {
        return $this->request('POST', '/users/@me/channels', ['recipient_id' => $recipientId]) ?? [];
    }

    public function getGuild(string $guildId, bool $withCounts = false): array
    {
        return $this->request('GET', "/guilds/{$guildId}", null, $withCounts ? ['with_counts' => true] : []) ?? [];
    }

    public function modifyGuild(string $guildId, array $payload, ?string $auditReason = null): array
    {
        return $this->request('PATCH', "/guilds/{$guildId}", $payload, [], $auditReason) ?? [];
    }

    public function getGuildChannels(string $guildId): array
    {
        return $this->request('GET', "/guilds/{$guildId}/channels") ?? [];
    }

    public function createGuildChannel(string $guildId, array $payload, ?string $auditReason = null): array
    {
        return $this->request('POST', "/guilds/{$guildId}/channels", $payload, [], $auditReason) ?? [];
    }

    public function getGuildRoles(string $guildId): array
    {
        return $this->request('GET', "/guilds/{$guildId}/roles") ?? [];
    }

    public function createGuildRole(string $guildId, array $payload, ?string $auditReason = null): array
    {
        return $this->request('POST', "/guilds/{$guildId}/roles", $payload, [], $auditReason) ?? [];
    }

    public function getChannel(string $channelId): array
    {
        return $this->request('GET', "/channels/{$channelId}") ?? [];
    }

    public function modifyChannel(string $channelId, array $payload, ?string $auditReason = null): array
    {
        return $this->request('PATCH', "/channels/{$channelId}", $payload, [], $auditReason) ?? [];
    }

    public function deleteChannel(string $channelId, ?string $auditReason = null): ?array
    {
        return $this->request('DELETE', "/channels/{$channelId}", null, [], $auditReason);
    }

    public function triggerTypingIndicator(string $channelId): void
    {
        $this->request('POST', "/channels/{$channelId}/typing");
    }

    public function getChannelMessages(string $channelId, array $query = []): array
    {
        return $this->request('GET', "/channels/{$channelId}/messages", null, $query) ?? [];
    }

    public function getChannelMessage(string $channelId, string $messageId): array
    {
        return $this->request('GET', "/channels/{$channelId}/messages/{$messageId}") ?? [];
    }

    public function createMessage(string $channelId, array $payload, array $files = []): array
    {
        return $this->request('POST', "/channels/{$channelId}/messages", $payload, [], null, [], null, $files) ?? [];
    }

    public function editMessage(string $channelId, string $messageId, array $payload): array
    {
        return $this->request('PATCH', "/channels/{$channelId}/messages/{$messageId}", $payload) ?? [];
    }

    public function deleteMessage(string $channelId, string $messageId, ?string $auditReason = null): void
    {
        $this->request('DELETE', "/channels/{$channelId}/messages/{$messageId}", null, [], $auditReason);
    }

    public function bulkDeleteMessages(string $channelId, array $messageIds, ?string $auditReason = null): void
    {
        $this->request('POST', "/channels/{$channelId}/messages/bulk-delete", ['messages' => $messageIds], [], $auditReason);
    }

    public function createReaction(string $channelId, string $messageId, string $emoji): void
    {
        $encoded = rawurlencode($emoji);
        $this->request('PUT', "/channels/{$channelId}/messages/{$messageId}/reactions/{$encoded}/@me");
    }

    public function deleteOwnReaction(string $channelId, string $messageId, string $emoji): void
    {
        $encoded = rawurlencode($emoji);
        $this->request('DELETE', "/channels/{$channelId}/messages/{$messageId}/reactions/{$encoded}/@me");
    }

    public function createPoll(string $channelId, array $poll, ?string $content = null): array
    {
        $payload = ['poll' => $poll];
        if ($content !== null) {
            $payload['content'] = $content;
        }
        return $this->createMessage($channelId, $payload);
    }

    public function getPollAnswerVoters(string $channelId, string $messageId, int $answerId, array $query = []): array
    {
        return $this->request('GET', "/channels/{$channelId}/polls/{$messageId}/answers/{$answerId}", null, $query) ?? [];
    }

    public function endPoll(string $channelId, string $messageId): array
    {
        return $this->request('POST', "/channels/{$channelId}/polls/{$messageId}/expire") ?? [];
    }

    public function getGlobalApplicationCommands(string $applicationId, bool $withLocalizations = false): array
    {
        return $this->request(
            'GET',
            "/applications/{$applicationId}/commands",
            null,
            $withLocalizations ? ['with_localizations' => true] : []
        ) ?? [];
    }

    public function createGlobalApplicationCommand(string $applicationId, array $payload): array
    {
        return $this->request('POST', "/applications/{$applicationId}/commands", $payload) ?? [];
    }

    public function bulkOverwriteGlobalApplicationCommands(string $applicationId, array $commands): array
    {
        return $this->request('PUT', "/applications/{$applicationId}/commands", $commands) ?? [];
    }

    public function editGlobalApplicationCommand(string $applicationId, string $commandId, array $payload): array
    {
        return $this->request('PATCH', "/applications/{$applicationId}/commands/{$commandId}", $payload) ?? [];
    }

    public function deleteGlobalApplicationCommand(string $applicationId, string $commandId): void
    {
        $this->request('DELETE', "/applications/{$applicationId}/commands/{$commandId}");
    }

    public function getGuildApplicationCommands(string $applicationId, string $guildId, bool $withLocalizations = false): array
    {
        return $this->request(
            'GET',
            "/applications/{$applicationId}/guilds/{$guildId}/commands",
            null,
            $withLocalizations ? ['with_localizations' => true] : []
        ) ?? [];
    }

    public function createGuildApplicationCommand(string $applicationId, string $guildId, array $payload): array
    {
        return $this->request('POST', "/applications/{$applicationId}/guilds/{$guildId}/commands", $payload) ?? [];
    }

    public function bulkOverwriteGuildApplicationCommands(string $applicationId, string $guildId, array $commands): array
    {
        return $this->request('PUT', "/applications/{$applicationId}/guilds/{$guildId}/commands", $commands) ?? [];
    }

    public function deleteGuildApplicationCommand(string $applicationId, string $guildId, string $commandId): void
    {
        $this->request('DELETE', "/applications/{$applicationId}/guilds/{$guildId}/commands/{$commandId}");
    }

    public function getGuildApplicationCommandsPermissions(string $applicationId, string $guildId): array
    {
        return $this->request('GET', "/applications/{$applicationId}/guilds/{$guildId}/commands/permissions") ?? [];
    }

    public function getApplicationCommandPermissions(string $applicationId, string $guildId, string $commandId): array
    {
        return $this->request('GET', "/applications/{$applicationId}/guilds/{$guildId}/commands/{$commandId}/permissions") ?? [];
    }

    public function editApplicationCommandPermissions(
        string $applicationId,
        string $guildId,
        string $commandId,
        array $permissions,
        string $bearerToken
    ): array {
        $auth = str_starts_with($bearerToken, 'Bearer ') ? $bearerToken : 'Bearer ' . $bearerToken;
        return $this->request(
            'PUT',
            "/applications/{$applicationId}/guilds/{$guildId}/commands/{$commandId}/permissions",
            ['permissions' => $permissions],
            [],
            null,
            [],
            $auth
        ) ?? [];
    }

    public function getGuildMember(string $guildId, string $userId): array
    {
        return $this->request('GET', "/guilds/{$guildId}/members/{$userId}") ?? [];
    }

    public function listGuildMembers(string $guildId, array $query = []): array
    {
        return $this->request('GET', "/guilds/{$guildId}/members", null, $query) ?? [];
    }

    public function addGuildMember(string $guildId, string $userId, string $accessToken, array $options = []): ?array
    {
        $payload = array_merge($options, ['access_token' => $accessToken]);
        return $this->request('PUT', "/guilds/{$guildId}/members/{$userId}", $payload);
    }

    public function modifyGuildMember(string $guildId, string $userId, array $payload, ?string $auditReason = null): array
    {
        return $this->request('PATCH', "/guilds/{$guildId}/members/{$userId}", $payload, [], $auditReason) ?? [];
    }

    public function setGuildMemberFlags(string $guildId, string $userId, int $flags, ?string $auditReason = null): array
    {
        return $this->modifyGuildMember($guildId, $userId, ['flags' => $flags], $auditReason);
    }

    public function removeGuildMember(string $guildId, string $userId, ?string $auditReason = null): void
    {
        $this->request('DELETE', "/guilds/{$guildId}/members/{$userId}", null, [], $auditReason);
    }

    public function addGuildMemberRole(string $guildId, string $userId, string $roleId, ?string $auditReason = null): void
    {
        $this->request('PUT', "/guilds/{$guildId}/members/{$userId}/roles/{$roleId}", null, [], $auditReason);
    }

    public function removeGuildMemberRole(string $guildId, string $userId, string $roleId, ?string $auditReason = null): void
    {
        $this->request('DELETE', "/guilds/{$guildId}/members/{$userId}/roles/{$roleId}", null, [], $auditReason);
    }

    public function createGuildBan(string $guildId, string $userId, array $payload = [], ?string $auditReason = null): void
    {
        $this->request('PUT', "/guilds/{$guildId}/bans/{$userId}", $payload, [], $auditReason);
    }

    public function bulkGuildBan(
        string $guildId,
        array $userIds,
        int $deleteMessageSeconds = 0,
        ?string $auditReason = null
    ): array {
        return $this->request(
            'POST',
            "/guilds/{$guildId}/bulk-ban",
            [
                'user_ids' => $userIds,
                'delete_message_seconds' => $deleteMessageSeconds,
            ],
            [],
            $auditReason
        ) ?? [];
    }

    public function getGuildPruneCount(string $guildId, int $days = 7, array $includeRoles = []): array
    {
        $query = ['days' => $days];
        if ($includeRoles !== []) {
            $query['include_roles'] = implode(',', $includeRoles);
        }
        return $this->request('GET', "/guilds/{$guildId}/prune", null, $query) ?? [];
    }

    public function beginGuildPrune(
        string $guildId,
        int $days = 7,
        bool $computePruneCount = true,
        array $includeRoles = [],
        ?string $auditReason = null
    ): array {
        $payload = [
            'days' => $days,
            'compute_prune_count' => $computePruneCount,
        ];
        if ($includeRoles !== []) {
            $payload['include_roles'] = $includeRoles;
        }
        return $this->request('POST', "/guilds/{$guildId}/prune", $payload, [], $auditReason) ?? [];
    }

    public function listDefaultSoundboardSounds(): array
    {
        return $this->request('GET', '/soundboard-default-sounds') ?? [];
    }

    public function listGuildSoundboardSounds(string $guildId): array
    {
        return $this->request('GET', "/guilds/{$guildId}/soundboard-sounds") ?? [];
    }

    public function getGuildSoundboardSound(string $guildId, string $soundId): array
    {
        return $this->request('GET', "/guilds/{$guildId}/soundboard-sounds/{$soundId}") ?? [];
    }

    public function createGuildSoundboardSound(
        string $guildId,
        string $name,
        string $soundDataUri,
        ?float $volume = 1.0,
        ?string $emojiId = null,
        ?string $emojiName = null,
        ?string $auditReason = null
    ): array {
        $payload = [
            'name' => $name,
            'sound' => $soundDataUri,
        ];
        if ($volume !== null) {
            $payload['volume'] = $volume;
        }
        if ($emojiId !== null) {
            $payload['emoji_id'] = $emojiId;
        }
        if ($emojiName !== null) {
            $payload['emoji_name'] = $emojiName;
        }
        return $this->request('POST', "/guilds/{$guildId}/soundboard-sounds", $payload, [], $auditReason) ?? [];
    }

    public function modifyGuildSoundboardSound(
        string $guildId,
        string $soundId,
        array $payload,
        ?string $auditReason = null
    ): array {
        return $this->request('PATCH', "/guilds/{$guildId}/soundboard-sounds/{$soundId}", $payload, [], $auditReason) ?? [];
    }

    public function deleteGuildSoundboardSound(string $guildId, string $soundId, ?string $auditReason = null): void
    {
        $this->request('DELETE', "/guilds/{$guildId}/soundboard-sounds/{$soundId}", null, [], $auditReason);
    }

    public function sendSoundboardSound(string $channelId, string $soundId, ?string $sourceGuildId = null): void
    {
        $payload = ['sound_id' => $soundId];
        if ($sourceGuildId !== null) {
            $payload['source_guild_id'] = $sourceGuildId;
        }
        $this->request('POST', "/channels/{$channelId}/send-soundboard-sound", $payload);
    }

    public function listAutoModerationRules(string $guildId): array
    {
        return $this->request('GET', "/guilds/{$guildId}/auto-moderation/rules") ?? [];
    }

    public function getAutoModerationRule(string $guildId, string $ruleId): array
    {
        return $this->request('GET', "/guilds/{$guildId}/auto-moderation/rules/{$ruleId}") ?? [];
    }

    public function createAutoModerationRule(string $guildId, array $payload, ?string $auditReason = null): array
    {
        return $this->request('POST', "/guilds/{$guildId}/auto-moderation/rules", $payload, [], $auditReason) ?? [];
    }

    public function modifyAutoModerationRule(
        string $guildId,
        string $ruleId,
        array $payload,
        ?string $auditReason = null
    ): array {
        return $this->request('PATCH', "/guilds/{$guildId}/auto-moderation/rules/{$ruleId}", $payload, [], $auditReason) ?? [];
    }

    public function deleteAutoModerationRule(string $guildId, string $ruleId, ?string $auditReason = null): void
    {
        $this->request('DELETE', "/guilds/{$guildId}/auto-moderation/rules/{$ruleId}", null, [], $auditReason);
    }

    public function getGuildAuditLog(string $guildId, array $query = []): array
    {
        return $this->request('GET', "/guilds/{$guildId}/audit-logs", null, $query) ?? [];
    }

    public function createStageInstance(array $payload, ?string $auditReason = null): array
    {
        return $this->request('POST', '/stage-instances', $payload, [], $auditReason) ?? [];
    }

    public function getStageInstance(string $channelId): array
    {
        return $this->request('GET', "/stage-instances/{$channelId}") ?? [];
    }

    public function modifyStageInstance(string $channelId, array $payload, ?string $auditReason = null): array
    {
        return $this->request('PATCH', "/stage-instances/{$channelId}", $payload, [], $auditReason) ?? [];
    }

    public function deleteStageInstance(string $channelId, ?string $auditReason = null): void
    {
        $this->request('DELETE', "/stage-instances/{$channelId}", null, [], $auditReason);
    }

    public function createWebhook(string $channelId, array $payload, ?string $auditReason = null): array
    {
        return $this->request('POST', "/channels/{$channelId}/webhooks", $payload, [], $auditReason) ?? [];
    }

    public function getChannelWebhooks(string $channelId): array
    {
        return $this->request('GET', "/channels/{$channelId}/webhooks") ?? [];
    }

    public function getGuildWebhooks(string $guildId): array
    {
        return $this->request('GET', "/guilds/{$guildId}/webhooks") ?? [];
    }

    public function getWebhook(string $webhookId, ?string $webhookToken = null): array
    {
        $path = $webhookToken !== null ? "/webhooks/{$webhookId}/{$webhookToken}" : "/webhooks/{$webhookId}";
        return $this->request('GET', $path, null, [], null, [], $webhookToken !== null ? '' : null) ?? [];
    }

    public function modifyWebhook(
        string $webhookId,
        array $payload,
        ?string $webhookToken = null,
        ?string $auditReason = null
    ): array {
        $path = $webhookToken !== null ? "/webhooks/{$webhookId}/{$webhookToken}" : "/webhooks/{$webhookId}";
        return $this->request('PATCH', $path, $payload, [], $auditReason, [], $webhookToken !== null ? '' : null) ?? [];
    }

    public function deleteWebhook(string $webhookId, ?string $webhookToken = null, ?string $auditReason = null): void
    {
        $path = $webhookToken !== null ? "/webhooks/{$webhookId}/{$webhookToken}" : "/webhooks/{$webhookId}";
        $this->request('DELETE', $path, null, [], $auditReason, [], $webhookToken !== null ? '' : null);
    }

    public function executeWebhook(string $webhookId, string $webhookToken, array $payload, array $query = []): ?array
    {
        return $this->request('POST', "/webhooks/{$webhookId}/{$webhookToken}", $payload, $query, null, [], '');
    }

    public function getApplicationRoleConnectionMetadataRecords(string $applicationId): array
    {
        return $this->request('GET', "/applications/{$applicationId}/role-connections/metadata") ?? [];
    }

    public function updateApplicationRoleConnectionMetadataRecords(string $applicationId, array $records): array
    {
        return $this->request('PUT', "/applications/{$applicationId}/role-connections/metadata", $records) ?? [];
    }

    public function listEntitlements(string $applicationId, array $query = []): array
    {
        return $this->request('GET', "/applications/{$applicationId}/entitlements", null, $query) ?? [];
    }

    public function createTestEntitlement(
        string $applicationId,
        string $skuId,
        string $ownerId,
        int $ownerType
    ): array {
        return $this->request('POST', "/applications/{$applicationId}/entitlements", [
            'sku_id' => $skuId,
            'owner_id' => $ownerId,
            'owner_type' => $ownerType,
        ]) ?? [];
    }

    public function deleteTestEntitlement(string $applicationId, string $entitlementId): void
    {
        $this->request('DELETE', "/applications/{$applicationId}/entitlements/{$entitlementId}");
    }
}
