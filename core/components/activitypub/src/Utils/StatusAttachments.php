<?php

namespace MatDave\ActivityPub\Utils;

final class StatusAttachments
{
    public const MAX_ATTACHMENTS = 4;
    public const MAX_URL_LENGTH = 2048;
    public const MAX_DESCRIPTION_LENGTH = 500;

    private const MIME_TYPES = [
        'avif' => 'image/avif',
        'gif' => 'image/gif',
        'jpeg' => 'image/jpeg',
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
        'svg' => 'image/svg+xml',
        'webp' => 'image/webp',
        'm4a' => 'audio/mp4',
        'mp3' => 'audio/mpeg',
        'ogg' => 'audio/ogg',
        'wav' => 'audio/wav',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'mov' => 'video/quicktime',
        'pdf' => 'application/pdf',
    ];

    /** Normalize submitted JSON or rows; false means invalid input. */
    public static function normalize(mixed $value): array|false
    {
        if (is_string($value)) {
            if ($value === '') {
                return [];
            }
            $value = json_decode($value, true);
            if (!is_array($value) || !array_is_list($value)) {
                return false;
            }
        }
        if (!is_array($value) || !array_is_list($value) || count($value) > self::MAX_ATTACHMENTS) {
            return false;
        }

        $attachments = [];
        foreach ($value as $item) {
            if (!is_array($item)) {
                return false;
            }
            $url = $item['url'] ?? '';
            $description = $item['description'] ?? '';
            if (!is_string($url) || !is_string($description)) {
                return false;
            }
            $url = trim($url);
            $description = trim($description);
            if ($url === '') {
                continue;
            }
            if (!self::validUrl($url)
                || !mb_check_encoding($url, 'UTF-8')
                || !mb_check_encoding($description, 'UTF-8')
                || mb_strlen($description, 'UTF-8') > self::MAX_DESCRIPTION_LENGTH
            ) {
                return false;
            }
            $attachments[] = ['url' => $url, 'description' => $description];
        }

        return $attachments;
    }

    /** Invalid or pre-upgrade stored values render as no attachments. */
    public static function fromStored(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        $attachments = self::normalize($value);
        return $attachments === false ? [] : $attachments;
    }

    public static function encode(array $attachments): string
    {
        return json_encode($attachments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** ActivityStreams attachment objects with absolute URLs and media types. */
    public static function toActivityStreams(array $attachments, string $siteUrl): array
    {
        $result = [];
        foreach ($attachments as $attachment) {
            $url = self::absoluteUrl($attachment['url'], $siteUrl);
            if ($url === null) {
                continue;
            }
            $path = (string)(parse_url($url, PHP_URL_PATH) ?? '');
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $mediaType = self::MIME_TYPES[$extension] ?? 'application/octet-stream';
            $type = str_starts_with($mediaType, 'image/') ? 'Image'
                : (str_starts_with($mediaType, 'audio/') ? 'Audio'
                    : (str_starts_with($mediaType, 'video/') ? 'Video' : 'Document'));
            $object = [
                'type' => $type,
                'mediaType' => $mediaType,
                'url' => $url,
            ];
            if ($attachment['description'] !== '') {
                $object['name'] = $attachment['description'];
            }
            $result[] = $object;
        }
        return $result;
    }

    private static function validUrl(string $url): bool
    {
        if (strlen($url) > self::MAX_URL_LENGTH
            || preg_match('/[\x00-\x20\x7f\\\\]/', $url)
            || str_starts_with($url, '//')
        ) {
            return false;
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }
        if (isset($parts['scheme'])) {
            return in_array(strtolower($parts['scheme']), ['http', 'https'], true)
                && isset($parts['host'])
                && !isset($parts['user'])
                && !isset($parts['pass'])
                && filter_var($url, FILTER_VALIDATE_URL) !== false;
        }
        return isset($parts['path']) && $parts['path'] !== ''
            && !isset($parts['host'])
            && !isset($parts['user'])
            && !isset($parts['pass']);
    }

    private static function absoluteUrl(string $url, string $siteUrl): ?string
    {
        if (preg_match('~^https?://~i', $url)) {
            return $url;
        }
        $site = parse_url($siteUrl);
        if (!is_array($site) || !in_array(strtolower((string)($site['scheme'] ?? '')), ['http', 'https'], true)
            || empty($site['host'])
        ) {
            return null;
        }
        $origin = $site['scheme'] . '://' . $site['host']
            . (isset($site['port']) ? ':' . $site['port'] : '');
        if (str_starts_with($url, '/')) {
            return $origin . $url;
        }
        return $origin . rtrim((string)($site['path'] ?? ''), '/') . '/' . $url;
    }
}