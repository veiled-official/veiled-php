<?php

declare(strict_types=1);

namespace Veiled\Compat;

final class DiscordPhpCompat
{
    public const DEFAULT_API_BASE = 'https://api.veiled.lol/api/v10';
    public const DEFAULT_GATEWAY_URL = 'wss://gateway.veiled.lol/?v=10&encoding=json&compress=zlib-stream';
    public const DEFAULT_CDN_BASE = 'https://cdn.veiled.lol';

    private const DISCORD_API_HOSTS = [
        'discord.com',
        'discordapp.com',
        'canary.discord.com',
        'ptb.discord.com',
    ];

    private const DISCORD_CDN_HOSTS = [
        'cdn.discordapp.com',
        'media.discordapp.net',
    ];

    private const DISCORD_GATEWAY_HOSTS = [
        'gateway.discord.gg',
        'gateway-us-east1-b.discord.gg',
        'gateway-us-east1-c.discord.gg',
        'gateway-us-east1-d.discord.gg',
    ];

    public static function apiBase(?string $override = null): string
    {
        if ($override !== null && trim($override) !== '') {
            return rtrim(trim($override), '/');
        }

        $env = getenv('VEILED_API_BASE');
        if (is_string($env) && trim($env) !== '') {
            return rtrim(trim($env), '/');
        }

        return self::DEFAULT_API_BASE;
    }

    public static function gatewayUrl(?string $override = null): string
    {
        if ($override !== null && trim($override) !== '') {
            return trim($override);
        }

        $env = getenv('VEILED_GATEWAY_URL');
        if (is_string($env) && trim($env) !== '') {
            return trim($env);
        }

        return self::DEFAULT_GATEWAY_URL;
    }

    public static function cdnBase(?string $override = null): string
    {
        if ($override !== null && trim($override) !== '') {
            return rtrim(trim($override), '/');
        }

        $env = getenv('VEILED_CDN_BASE');
        if (is_string($env) && trim($env) !== '') {
            return rtrim(trim($env), '/');
        }

        return self::DEFAULT_CDN_BASE;
    }

    public static function rewriteUrl(
        string $url,
        ?string $apiBase = null,
        ?string $gatewayUrl = null,
        ?string $cdnBase = null
    ): string {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['host'])) {
            return $url;
        }

        $host = strtolower($parts['host']);
        $path = $parts['path'] ?? '';
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';
        $fragment = isset($parts['fragment']) ? '#' . $parts['fragment'] : '';

        if (in_array($host, self::DISCORD_API_HOSTS, true)) {
            $targetApi = self::apiBase($apiBase);
            $suffix = preg_replace('#^/api(?:/v\d+)?#i', '', $path);
            $suffix = is_string($suffix) ? $suffix : $path;
            return $targetApi . $suffix . $query . $fragment;
        }

        if (in_array($host, self::DISCORD_CDN_HOSTS, true)) {
            $targetCdn = self::cdnBase($cdnBase);
            return $targetCdn . $path . $query . $fragment;
        }

        if (in_array($host, self::DISCORD_GATEWAY_HOSTS, true) || str_ends_with($host, '.discord.gg')) {
            $targetGateway = self::gatewayUrl($gatewayUrl);
            if ($query === '') {
                return $targetGateway;
            }
            $gwParts = parse_url($targetGateway);
            if (!is_array($gwParts) || !isset($gwParts['scheme'], $gwParts['host'])) {
                return $targetGateway;
            }
            $port = isset($gwParts['port']) ? ':' . $gwParts['port'] : '';
            $gwPath = $gwParts['path'] ?? '/';
            return $gwParts['scheme'] . '://' . $gwParts['host'] . $port . $gwPath . $query . $fragment;
        }

        return $url;
    }

    public static function discordPhpOptions(
        string $token,
        array $extraOptions = [],
        ?string $apiBase = null,
        ?string $gatewayUrl = null,
        ?string $cdnBase = null
    ): array {
        return array_merge([
            'token' => $token,
            'base_url' => self::apiBase($apiBase),
            'gateway_url' => self::gatewayUrl($gatewayUrl),
            'cdn_url' => self::cdnBase($cdnBase),
        ], $extraOptions);
    }
}
