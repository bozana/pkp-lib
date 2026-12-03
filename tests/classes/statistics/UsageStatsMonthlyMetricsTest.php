<?php

/**
 * @file tests/classes/statistics/UsageStatsMonthlyMetricsTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class UsageStatsMonthlyMetricsTest
 *
 * @ingroup tests_classes_statistics
 *
 * @brief Tests that compiling the monthly usage stats and deleting the daily ones can be retried
 *  without losing usage stats, that the compile jobs skip a log file without temporary records,
 *  and that the usage stats jobs fail on timeout.
 */

namespace PKP\tests\classes\statistics;

use APP\core\Application;
use APP\statistics\StatisticsHelper;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\jobs\statistics\CompileMetricsFromTemporaryRecordsJob;
use PKP\jobs\statistics\CompileMonthlyMetrics;
use PKP\jobs\statistics\CompileSubmissionMetrics;
use PKP\jobs\statistics\DeleteCompiledDailyMetrics;
use PKP\jobs\statistics\RemoveDoubleClicks;
use PKP\jobs\statistics\UsageStatsJob;
use PKP\services\queryBuilders\PKPStatsGeoQueryBuilder;
use PKP\services\queryBuilders\PKPStatsSushiQueryBuilder;
use PKP\site\Site;
use PKP\tests\DatabaseTestCase;

#[CoversClass(PKPStatsGeoQueryBuilder::class)]
#[CoversClass(PKPStatsSushiQueryBuilder::class)]
#[CoversClass(DeleteCompiledDailyMetrics::class)]
#[CoversClass(CompileMetricsFromTemporaryRecordsJob::class)]
#[CoversClass(UsageStatsJob::class)]
class UsageStatsMonthlyMetricsTest extends DatabaseTestCase
{
    private int $contextId;
    private int $submissionId;

    protected function getAffectedTables(): array
    {
        return [
            'metrics_submission_geo_daily',
            'metrics_submission_geo_monthly',
            'metrics_counter_submission_daily',
            'metrics_counter_submission_monthly',
            'metrics_counter_submission_institution_daily',
            'metrics_counter_submission_institution_monthly',
            'usage_stats_total_temporary_records',
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The metrics tables have foreign keys to the journal/server and submission tables
        $contextIdColumn = Application::getContextDAO()->primaryKeyColumn;
        $contextId = DB::table(Application::getContextDAO()->tableName)->min($contextIdColumn);
        $submissionId = $contextId ? DB::table('submissions')->where('context_id', $contextId)->min('submission_id') : null;
        if (!$submissionId) {
            $this->markTestSkipped('Needs a context with a submission.');
        }
        $this->contextId = (int) $contextId;
        $this->submissionId = (int) $submissionId;

        foreach ($this->getAffectedTables() as $table) {
            DB::table($table)->delete();
        }
    }

    public function testCompileMonthlyMetrics(): void
    {
        $this->insertDailyMetrics('2020-01-10', 2);
        $this->insertDailyMetrics('2020-01-20', 3);
        $this->insertDailyMetrics('2020-02-01', 7);

        $this->compileMonthlyMetrics('202001');

        $this->assertSame(5, $this->getMonthlyGeoMetric('202001'));
        $this->assertSame(5, $this->getMonthlyCounterMetric('202001'));
    }

    public function testCompileMonthlyMetricsAgainReplacesThem(): void
    {
        $this->insertDailyMetrics('2020-01-10', 2);
        $this->compileMonthlyMetrics('202001');
        $this->insertDailyMetrics('2020-01-20', 3);

        $this->compileMonthlyMetrics('202001');

        $this->assertSame(5, $this->getMonthlyGeoMetric('202001'));
        $this->assertSame(5, $this->getMonthlyCounterMetric('202001'));
    }

    /**
     * A retried job must not wipe the monthly usage stats, after the daily ones were deleted.
     */
    public function testCompileMonthlyMetricsWithoutDailyMetricsKeepsThem(): void
    {
        $this->insertDailyMetrics('2020-01-10', 2);
        $this->compileMonthlyMetrics('202001');
        $this->deleteAllDailyMetrics();

        $this->compileMonthlyMetrics('202001');

        $this->assertSame(2, $this->getMonthlyGeoMetric('202001'));
        $this->assertSame(2, $this->getMonthlyCounterMetric('202001'));
    }

    public function testDeleteCompiledDailyMetrics(): void
    {
        $this->insertDailyMetrics('2020-01-10', 2);
        $this->insertDailyMetrics('2020-01-20', 3);
        $this->compileMonthlyMetrics('202001');
        $this->insertDailyMetrics('2020-02-10', 4);

        $this->assertTrue(app()->get('geoStats')->deleteCompiledDailyMetrics('202001'));
        $this->assertTrue(app()->get('sushiStats')->deleteCompiledDailyMetrics('202001'));

        $this->assertSame(['2020-02-10'], $this->getDays('metrics_submission_geo_daily'));
        $this->assertSame(['2020-02-10'], $this->getDays('metrics_counter_submission_daily'));
        $this->assertSame(5, $this->getMonthlyGeoMetric('202001'));
        $this->assertSame(5, $this->getMonthlyCounterMetric('202001'));
    }

    /**
     * E.g. after a failed CompileMonthlyMetrics: the daily usage stats are needed to compile the month again.
     */
    public function testDeleteCompiledDailyMetricsKeepsThemIfTheMonthWasNotCompiledFromThem(): void
    {
        // never compiled
        $this->insertDailyMetrics('2020-01-10', 2);
        // compiled, but with a daily metric added afterwards
        $this->insertDailyMetrics('2020-02-10', 3);
        $this->compileMonthlyMetrics('202002');
        $this->insertDailyMetrics('2020-02-11', 1);

        foreach (['202001', '202002'] as $month) {
            $this->assertFalse(app()->get('geoStats')->deleteCompiledDailyMetrics($month), $month);
            $this->assertFalse(app()->get('sushiStats')->deleteCompiledDailyMetrics($month), $month);
        }

        $expectedDays = ['2020-01-10', '2020-02-10', '2020-02-11'];
        $this->assertSame($expectedDays, $this->getDays('metrics_submission_geo_daily'));
        $this->assertSame($expectedDays, $this->getDays('metrics_counter_submission_daily'));
    }

    public function testDeleteCompiledDailyMetricsOfAMonthWithoutDailyMetrics(): void
    {
        $this->insertDailyMetrics('2020-01-10', 2);
        $this->compileMonthlyMetrics('202001');
        $this->deleteAllDailyMetrics();

        $this->assertTrue(app()->get('geoStats')->deleteCompiledDailyMetrics('202001'));
        $this->assertTrue(app()->get('sushiStats')->deleteCompiledDailyMetrics('202001'));
        $this->assertSame(2, $this->getMonthlyGeoMetric('202001'));
        $this->assertSame(2, $this->getMonthlyCounterMetric('202001'));
    }

    public function testGetDailyMetricsMonthsBefore(): void
    {
        $this->insertDailyMetrics('2020-03-10', 1);
        $this->insertDailyMetrics('2020-01-10', 1);
        $this->insertDailyMetrics('2020-01-20', 1);
        $this->insertDailyMetrics('2020-04-01', 1);

        $this->assertSame(['202001', '202003'], app()->get('geoStats')->getDailyMetricsMonthsBefore('2020-04-01'));
        $this->assertSame(['202001', '202003'], app()->get('sushiStats')->getDailyMetricsMonthsBefore('2020-04-01'));
    }

    public function testDeleteCompiledDailyMetricsJob(): void
    {
        $this->insertDailyMetrics('2020-01-10', 2);
        $this->compileMonthlyMetrics('202001');

        $site = new Site();
        $site->setData('keepDailyUsageStats', true);
        (new DeleteCompiledDailyMetrics('202001', $site))->handle();
        $this->assertSame(['2020-01-10'], $this->getDays('metrics_submission_geo_daily'));
        $this->assertSame(['2020-01-10'], $this->getDays('metrics_counter_submission_daily'));

        $site->setData('keepDailyUsageStats', false);
        (new DeleteCompiledDailyMetrics('202001', $site))->handle();
        $this->assertSame([], $this->getDays('metrics_submission_geo_daily'));
        $this->assertSame([], $this->getDays('metrics_counter_submission_daily'));
    }

    public function testCompileJobsSkipALogFileWithoutTemporaryRecords(): void
    {
        $loadId = 'usage_events_20200110.log';
        $job = new CompileSubmissionMetrics($loadId);
        $handled = false;
        $runMiddleware = function () use ($job, &$handled) {
            $job->middleware()[0]($job, function () use (&$handled) {
                $handled = true;
            });
        };

        $runMiddleware();
        $this->assertFalse($handled);

        DB::table('usage_stats_total_temporary_records')->insert([
            'date' => '2020-01-10 10:00:00',
            'ip' => 'ip1',
            'user_agent' => 'ua1',
            'line_number' => 1,
            'canonical_url' => 'url1',
            'context_id' => $this->contextId,
            'submission_id' => $this->submissionId,
            'assoc_type' => Application::ASSOC_TYPE_SUBMISSION,
            'load_id' => $loadId,
        ]);
        $runMiddleware();
        $this->assertTrue($handled);
    }

    /**
     * A timed-out job must not start again next to its still running query.
     */
    public function testUsageStatsJobsFailOnTimeout(): void
    {
        $site = new Site();
        foreach ([new RemoveDoubleClicks('usage_events_20200110.log'), new CompileSubmissionMetrics('usage_events_20200110.log'), new CompileMonthlyMetrics('202001', $site), new DeleteCompiledDailyMetrics('202001', $site)] as $job) {
            $this->assertTrue($job->failOnTimeout, get_class($job));
        }
    }

    private function compileMonthlyMetrics(string $month): void
    {
        app()->get('geoStats')->compileMonthlyMetrics($month);
        app()->get('sushiStats')->compileMonthlyMetrics($month);
    }

    private function insertDailyMetrics(string $date, int $metric): void
    {
        $loadId = 'usage_events_' . str_replace('-', '', $date) . '.log';
        DB::table('metrics_submission_geo_daily')->insert([
            'load_id' => $loadId,
            'context_id' => $this->contextId,
            'submission_id' => $this->submissionId,
            'country' => 'DE',
            'region' => '',
            'city' => '',
            'date' => $date,
            'metric' => $metric,
            'metric_unique' => $metric,
        ]);
        DB::table('metrics_counter_submission_daily')->insert(array_merge(
            [
                'load_id' => $loadId,
                'context_id' => $this->contextId,
                'submission_id' => $this->submissionId,
                'date' => $date,
            ],
            array_fill_keys(StatisticsHelper::getCounterMetricsColumns(), $metric)
        ));
    }

    private function deleteAllDailyMetrics(): void
    {
        DB::table('metrics_submission_geo_daily')->delete();
        DB::table('metrics_counter_submission_daily')->delete();
    }

    private function getMonthlyGeoMetric(string $month): int
    {
        return (int) DB::table('metrics_submission_geo_monthly')->where('month', $month)->sum('metric');
    }

    private function getMonthlyCounterMetric(string $month): int
    {
        return (int) DB::table('metrics_counter_submission_monthly')->where('month', $month)->sum(StatisticsHelper::getCounterMetricsColumns()[0]);
    }

    private function getDays(string $dailyTable): array
    {
        return DB::table($dailyTable)
            ->orderBy('date')
            ->pluck('date')
            ->map(fn ($date) => substr($date, 0, 10))
            ->all();
    }
}
