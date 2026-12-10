<?php

namespace MatDave\ActivityPub\Tests\Unit\Service;

use MatDave\ActivityPub\Service;
use PHPUnit\Framework\TestCase;

/**
 * The normalization of the activitypub.base_path setting: leading slash,
 * no trailing slash, an unset or empty value falls back to the default.
 *
 * Port of tests/ap_phase6a_test.php section 1 — one test method per old
 * check(), the old label named in a comment on the matching assertion.
 */
final class NormalizeBasePathTest extends TestCase
{
    /** 1 null falls back */
    public function test_null_falls_back(): void
    {
        self::assertSame('/activitypub', Service::normalizeBasePath(null));
    }

    /** 1 empty falls back */
    public function test_empty_falls_back(): void
    {
        self::assertSame('/activitypub', Service::normalizeBasePath(''));
    }

    /** 1 slash-only falls back */
    public function test_slash_only_falls_back(): void
    {
        self::assertSame('/activitypub', Service::normalizeBasePath('/'));
    }

    /** 1 missing leading slash */
    public function test_missing_leading_slash(): void
    {
        self::assertSame('/activitypub', Service::normalizeBasePath('activitypub'));
    }

    /** 1 already normalized */
    public function test_already_normalized(): void
    {
        self::assertSame('/activitypub', Service::normalizeBasePath('/activitypub'));
    }

    /** 1 trailing slash removed */
    public function test_trailing_slash_removed(): void
    {
        self::assertSame('/activitypub', Service::normalizeBasePath('/activitypub/'));
    }

    /** 1 nested path kept */
    public function test_nested_path_kept(): void
    {
        self::assertSame('/api/base', Service::normalizeBasePath('/api/base/'));
    }

    /** 1 nested path without slashes */
    public function test_nested_path_without_slashes(): void
    {
        self::assertSame('/api/base', Service::normalizeBasePath('api/base'));
    }

    /** 1 double slashes collapse */
    public function test_double_slashes_collapse(): void
    {
        self::assertSame('/fed', Service::normalizeBasePath('//fed//'));
    }

    /** 1 default constant */
    public function test_default_constant(): void
    {
        self::assertSame('/activitypub', Service::DEFAULT_BASE_PATH);
    }
}
