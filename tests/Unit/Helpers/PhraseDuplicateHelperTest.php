<?php

namespace Tests\Unit\Helpers;

use App\Helpers\PhraseDuplicateHelper;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PhraseDuplicateHelperTest extends TestCase
{
    #[Test]
    public function test_normalizes_phrase_with_trim_and_lowercase(): void
    {
        $this->assertSame('болт гост', PhraseDuplicateHelper::normalize('  Болт ГОСТ  '));
    }

    #[Test]
    public function test_detects_duplicate_keys_across_regions(): void
    {
        $regions = [
            ['phrases' => ['болт', 'гайка']],
            ['phrases' => ['Гайка']],
        ];

        $this->assertSame(['гайка'], PhraseDuplicateHelper::duplicateKeys($regions));
    }

    #[Test]
    public function test_is_valid_for_save_requires_region_code_and_non_empty_phrases(): void
    {
        $valid = [
            ['code' => 213, 'phrases' => ['болт высокопрочный цена']],
        ];

        $invalid = [
            ['code' => null, 'phrases' => ['болт']],
        ];

        $this->assertTrue(PhraseDuplicateHelper::isValidForSave($valid));
        $this->assertFalse(PhraseDuplicateHelper::isValidForSave($invalid));
        $this->assertFalse(PhraseDuplicateHelper::isValidForSave([]));
    }

    #[Test]
    public function test_counts_non_empty_phrases_across_regions(): void
    {
        $regions = [
            ['code' => 213, 'phrases' => ['болт', '', 'гайка']],
            ['code' => 54, 'phrases' => ['  ', 'шайба']],
        ];

        $this->assertSame(3, PhraseDuplicateHelper::countNonEmptyPhrases($regions));
    }

    #[Test]
    public function test_exceeds_phrase_limit_uses_config_max(): void
    {
        config(['services.yandex_search_api.max_phrases_per_run' => 2]);

        $within = [
            ['code' => 213, 'phrases' => ['а', 'б']],
        ];
        $over = [
            ['code' => 213, 'phrases' => ['а', 'б', 'в']],
        ];

        $this->assertFalse(PhraseDuplicateHelper::exceedsPhraseLimit($within));
        $this->assertTrue(PhraseDuplicateHelper::exceedsPhraseLimit($over));
        $this->assertFalse(PhraseDuplicateHelper::exceedsPhraseLimit($over, 3));
    }

    #[Test]
    public function test_regions_match_ignores_empty_phrases_and_region_order(): void
    {
        $left = [
            ['code' => 54, 'phrases' => ['шайба', '']],
            ['code' => 213, 'phrases' => ['болт', '  ']],
        ];
        $right = [
            ['code' => 213, 'phrases' => ['болт']],
            ['code' => 54, 'phrases' => ['шайба']],
        ];

        $this->assertTrue(PhraseDuplicateHelper::regionsMatch($left, $right));
        $this->assertFalse(PhraseDuplicateHelper::regionsMatch(
            $left,
            [['code' => 213, 'phrases' => ['болт', 'гайка']]],
        ));
    }
}
