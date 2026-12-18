<?php

declare(strict_types=1);

namespace ChartaVacua\Tests;

/**
 * A clearly fake `app.secret_key` for tests: base64 of the 32 bytes
 * "charta-fake-test-key-0123456789!". Never a real secret.
 */
final class TestSecretKey
{
    public const string BASE64 = 'Y2hhcnRhLWZha2UtdGVzdC1rZXktMDEyMzQ1Njc4OSE=';

    /** Environment variable that carries the key (env only). */
    public const string ENV_NAME = 'CHARTA_APP__SECRET_KEY';

    private function __construct() {}

    /**
     * @return array<string, string> one environment entry
     */
    public static function env(): array
    {
        return [self::ENV_NAME => self::BASE64];
    }
}
