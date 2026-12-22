<?php

namespace Tests\Unit;

use App\Services\CustomerIdentity;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class CustomerIdentityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-22'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_validates_personal_code_and_omocodia_checksum_on_original_letters(): void
    {
        $identity = new CustomerIdentity;
        foreach (['RSSMRA80A01H501U', ' rssmra80a01h501u ', 'RSSMRA80A01H50MM', 'RSSMRALNAQMHRLMY', 'RSSMRA00B29H501Y'] as $valid) {
            self::assertTrue($identity->isValid($valid), $valid);
        }
        foreach (['RSSMRA80A01H50MU', 'RSSMRA80B31H501W', 'RSSMRA80A40H501Z', 'RSSMRA80A01H50', 'RSSMRA80A01H501A', 'RSSMRA80X01H501U'] as $invalid) {
            self::assertFalse($identity->isValid($invalid), $invalid);
        }
    }

    public function test_scanned_code_keeps_the_original_omocodia_identity(): void
    {
        $identity = new CustomerIdentity;
        self::assertSame('RSSMRALNAQMHRLMY', $identity->parseHealthCard('123 rssmralnaqmhrlmy 999'));
    }
}
