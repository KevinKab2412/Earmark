<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    /** @var array{private: string, public: string}|null */
    private static ?array $passportKeys = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->usePassportTestKeys();
    }

    /**
     * Passport signs and checks tokens with an RSA key pair. Tests get a throwaway pair made in memory once
     * per run, so no key is ever written to disk or committed.
     */
    private function usePassportTestKeys(): void
    {
        if (self::$passportKeys === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            assert($key !== false);
            openssl_pkey_export($key, $private);
            $details = openssl_pkey_get_details($key);
            assert(is_array($details) && is_string($private));
            self::$passportKeys = ['private' => $private, 'public' => $details['key']];
        }

        config([
            'passport.private_key' => self::$passportKeys['private'],
            'passport.public_key' => self::$passportKeys['public'],
        ]);
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
