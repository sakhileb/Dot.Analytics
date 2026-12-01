<?php

namespace Tests\Feature\Analytics;

use App\Services\ReportGenerationService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** EA-1 S-07 / P-03: a report never asks for "no limit" or for more than 5,000 rows. */
class ReportRowLimitTest extends TestCase
{
    /** @return array<string, array{0: array<string, mixed>, 1: int}> */
    public static function limits(): array
    {
        return [
            'default' => [[], 500],
            'asked' => [['limit' => '50'], 50],
            'too many' => [['limit' => 1000000], ReportGenerationService::MAX_ROWS],
            'sqlite no-limit' => [['limit' => -1], 1],
            'nonsense' => [['limit' => 'all'], 1],
        ];
    }

    #[DataProvider('limits')]
    public function test_the_row_limit_is_clamped(array $options, int $expected): void
    {
        $this->assertSame($expected, ReportGenerationService::rowLimit($options));
    }
}
