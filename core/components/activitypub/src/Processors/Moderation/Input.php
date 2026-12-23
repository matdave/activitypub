<?php

namespace MatDave\ActivityPub\Processors\Moderation;

use MODX\Revolution\modX;

final class Input
{
    public const MAX_URI_LENGTH = 2048;
    public const MAX_REASON_LENGTH = 4000;

    public static function remoteUri(modX $modx, mixed $uri): bool
    {
        if (!is_string($uri) || $uri === '' || strlen($uri) > self::MAX_URI_LENGTH
            || preg_match('/[\x00-\x20\x7f\\\\]/', $uri)
            || preg_match('/%(?![0-9a-f]{2})|%(?:0[0-9a-f]|1[0-9a-f]|20|5c|7f)/i', $uri)
            || filter_var($uri, FILTER_VALIDATE_URL) === false
        ) {
            return false;
        }
        $parts = parse_url($uri);
        if (!is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
        ) {
            return false;
        }
        $host = strtolower(rtrim($parts['host'], '.'));
        $localHost = strtolower(rtrim((string)parse_url((string)$modx->getOption('site_url', null, ''), PHP_URL_HOST), '.'));
        if ($host === $localHost || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false
            || !str_contains($host, '.') || preg_match('/(?:^|\.)(?:localhost|local|internal|invalid|test)$/', $host)
        ) {
            return false;
        }
        return (bool)preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $host)
            && !preg_match('/^(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+))*$/i', $host);
    }

    public static function reason(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '' && mb_check_encoding($value, 'UTF-8')
            && mb_strlen($value, 'UTF-8') <= self::MAX_REASON_LENGTH
            && !preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value);
    }

    public static function id(mixed $value): ?int
    {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/^[1-9][0-9]*$/', (string)$value)) {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id === false ? null : $id;
    }
}