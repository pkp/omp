<?php

/**
 * @file tests/classes/statistics/UsageStatsUniqueClicksTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class UsageStatsUniqueClicksTest
 *
 * @ingroup tests_classes_statistics
 *
 * @brief Tests for the counting of unique book, chapter and title clicks
 *  in the usage stats temporary tables, following COUNTER 7.3.
 */

namespace APP\tests\classes\statistics;

use APP\core\Application;
use APP\statistics\TemporaryItemInvestigationsDAO;
use APP\statistics\TemporaryItemRequestsDAO;
use APP\statistics\TemporaryTitleInvestigationsDAO;
use APP\statistics\TemporaryTitleRequestsDAO;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PKP\db\DAORegistry;
use PKP\tests\DatabaseTestCase;

#[CoversClass(TemporaryItemInvestigationsDAO::class)]
#[CoversClass(TemporaryItemRequestsDAO::class)]
#[CoversClass(TemporaryTitleInvestigationsDAO::class)]
#[CoversClass(TemporaryTitleRequestsDAO::class)]
class UsageStatsUniqueClicksTest extends DatabaseTestCase
{
    private const LOAD_ID = 'usage_events_20260101.log';

    private int $contextId;

    /** @var int[] */
    private array $submissionIds;

    /** @var int[][] Chapter IDs per submission */
    private array $chapterIds;

    protected function getAffectedTables(): array
    {
        return [
            'usage_stats_unique_item_investigations_temporary_records',
            'usage_stats_unique_item_requests_temporary_records',
            'usage_stats_unique_title_investigations_temporary_records',
            'usage_stats_unique_title_requests_temporary_records',
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The temporary tables have foreign keys to the press, submission and chapter tables
        $contextId = DB::table('presses')->min('press_id');
        $chapters = DB::table('submission_chapters as c')
            ->join('publications as p', 'p.publication_id', '=', 'c.publication_id')
            ->join('submissions as s', 's.submission_id', '=', 'p.submission_id')
            ->where('s.context_id', $contextId)
            ->orderBy('s.submission_id')
            ->orderBy('c.chapter_id')
            ->get(['s.submission_id', 'c.chapter_id'])
            ->groupBy('submission_id')
            ->filter(fn ($submissionChapters) => $submissionChapters->count() >= 2)
            ->take(2);
        if ($chapters->count() < 2) {
            $this->markTestSkipped('Needs a press with at least two submissions with two chapters each.');
        }
        $this->contextId = (int) $contextId;
        $this->submissionIds = $chapters->keys()->map(fn ($id) => (int) $id)->all();
        $this->chapterIds = $chapters->values()->map(fn ($submissionChapters) => $submissionChapters->pluck('chapter_id')->map(fn ($id) => (int) $id)->all())->all();

        foreach ($this->getAffectedTables() as $table) {
            DB::table($table)->delete();
        }
    }

    /**
     * Each row: [line number, time, submission (index 0-1), chapter (null for the book, or index 0-1 in the submission), ip].
     * Rows of the same reader for the same book, or for the same chapter, in the same clock hour
     * are one unique click; only the last one is kept.
     */
    public static function uniqueItemClicksProvider(): array
    {
        return [
            'book: two clicks in the same hour' => [
                [[1, '10:05:00', 0, null], [2, '10:40:00', 0, null]],
                [2],
            ],
            'book: clicks in two hours, less than 60 minutes apart' => [
                [[1, '10:59:00', 0, null], [2, '11:01:00', 0, null]],
                [1, 2],
            ],
            'chapter: two clicks in the same hour' => [
                [[1, '10:05:00', 0, 0], [2, '10:40:00', 0, 0]],
                [2],
            ],
            'chapter: clicks in two hours, less than 60 minutes apart' => [
                [[1, '10:59:00', 0, 0], [2, '11:01:00', 0, 0]],
                [1, 2],
            ],
            'different chapters of the same book' => [
                [[1, '10:05:00', 0, 0], [2, '10:06:00', 0, 1]],
                [1, 2],
            ],
            'the book and one of its chapters' => [
                [[1, '10:05:00', 0, null], [2, '10:06:00', 0, 0]],
                [1, 2],
            ],
            'different books' => [
                [[1, '10:05:00', 0, null], [2, '10:06:00', 1, null]],
                [1, 2],
            ],
            'the same chapter, different readers' => [
                [[1, '10:05:00', 0, 0, 'ip1'], [2, '10:06:00', 0, 0, 'ip2']],
                [1, 2],
            ],
        ];
    }

    #[DataProvider('uniqueItemClicksProvider')]
    public function testCompileUniqueItemInvestigations(array $rows, array $expectedLineNumbers): void
    {
        $this->assertUniqueItemClicks('TemporaryItemInvestigationsDAO', 'usage_stats_unique_item_investigations_temporary_records', $rows, $expectedLineNumbers);
    }

    #[DataProvider('uniqueItemClicksProvider')]
    public function testCompileUniqueItemRequests(array $rows, array $expectedLineNumbers): void
    {
        $this->assertUniqueItemClicks('TemporaryItemRequestsDAO', 'usage_stats_unique_item_requests_temporary_records', $rows, $expectedLineNumbers);
    }

    /**
     * Same row format as above.
     * A title is the whole book: all its clicks, of the book and of its chapters,
     * by the same reader in the same clock hour are one unique click.
     */
    public static function uniqueTitleClicksProvider(): array
    {
        return [
            'book: two clicks in the same hour' => [
                [[1, '10:05:00', 0, null], [2, '10:40:00', 0, null]],
                [2],
            ],
            'the book and one of its chapters in the same hour' => [
                [[1, '10:05:00', 0, null], [2, '10:40:00', 0, 0]],
                [2],
            ],
            'two chapters of the same book in the same hour' => [
                [[1, '10:05:00', 0, 0], [2, '10:40:00', 0, 1]],
                [2],
            ],
            'clicks in two hours, less than 60 minutes apart' => [
                [[1, '10:59:00', 0, null], [2, '11:01:00', 0, 0]],
                [1, 2],
            ],
            'different books' => [
                [[1, '10:05:00', 0, 0], [2, '10:06:00', 1, 0]],
                [1, 2],
            ],
            'different readers' => [
                [[1, '10:05:00', 0, null, 'ip1'], [2, '10:06:00', 0, null, 'ip2']],
                [1, 2],
            ],
        ];
    }

    #[DataProvider('uniqueTitleClicksProvider')]
    public function testCompileUniqueTitleInvestigations(array $rows, array $expectedLineNumbers): void
    {
        $this->assertUniqueTitleClicks('TemporaryTitleInvestigationsDAO', 'usage_stats_unique_title_investigations_temporary_records', $rows, $expectedLineNumbers);
    }

    #[DataProvider('uniqueTitleClicksProvider')]
    public function testCompileUniqueTitleRequests(array $rows, array $expectedLineNumbers): void
    {
        $this->assertUniqueTitleClicks('TemporaryTitleRequestsDAO', 'usage_stats_unique_title_requests_temporary_records', $rows, $expectedLineNumbers);
    }

    private function assertUniqueItemClicks(string $daoName, string $table, array $rows, array $expectedLineNumbers): void
    {
        $this->insertRows($table, $rows);

        // In the order of the CompileUniqueInvestigations and CompileUniqueRequests jobs
        $dao = DAORegistry::getDAO($daoName);
        $dao->compileBookItemUniqueClicks(self::LOAD_ID);
        $dao->compileChapterItemUniqueClicks(self::LOAD_ID);

        $this->assertSame($expectedLineNumbers, $this->getLineNumbers($table));
    }

    private function assertUniqueTitleClicks(string $daoName, string $table, array $rows, array $expectedLineNumbers): void
    {
        $this->insertRows($table, $rows);

        DAORegistry::getDAO($daoName)->compileTitleUniqueClicks(self::LOAD_ID);

        $this->assertSame($expectedLineNumbers, $this->getLineNumbers($table));
    }

    private function insertRows(string $table, array $rows): void
    {
        foreach ($rows as $row) {
            [$lineNumber, $time, $submission, $chapter, $ip] = $row + [4 => 'ip1'];
            DB::table($table)->insert([
                'date' => '2026-01-01 ' . $time,
                'ip' => $ip,
                'user_agent' => 'ua1',
                'line_number' => $lineNumber,
                'context_id' => $this->contextId,
                'submission_id' => $this->submissionIds[$submission],
                'chapter_id' => $chapter === null ? null : $this->chapterIds[$submission][$chapter],
                'assoc_type' => $chapter === null ? Application::ASSOC_TYPE_SUBMISSION : Application::ASSOC_TYPE_CHAPTER,
                'load_id' => self::LOAD_ID,
            ]);
        }
    }

    private function getLineNumbers(string $table): array
    {
        return DB::table($table)
            ->where('load_id', self::LOAD_ID)
            ->orderBy('line_number')
            ->pluck('line_number')
            ->map(fn ($lineNumber) => (int) $lineNumber)
            ->all();
    }
}
