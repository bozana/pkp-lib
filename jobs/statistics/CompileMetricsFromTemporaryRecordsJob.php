<?php

/**
 * @file jobs/statistics/CompileMetricsFromTemporaryRecordsJob.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class CompileMetricsFromTemporaryRecordsJob
 *
 * @ingroup jobs
 *
 * @brief Base class for the jobs that delete the metrics of a log file from a metrics table
 *  and compile them again from the log file's temporary records.
 */

namespace PKP\jobs\statistics;

use Closure;
use PKP\db\DAORegistry;
use PKP\statistics\PKPTemporaryTotalsDAO;

abstract class CompileMetricsFromTemporaryRecordsJob extends UsageStatsJob
{
    /** The log file name */
    protected string $loadId;

    /**
     * Skip the job if there are no temporary records for the log file, e.g. when a failed job is retried
     * after the temporary records were deleted. Otherwise the job would delete the metrics and add nothing.
     */
    public function middleware(): array
    {
        return [
            function (object $job, Closure $next) {
                $temporaryTotalsDao = DAORegistry::getDAO('TemporaryTotalsDAO'); /** @var PKPTemporaryTotalsDAO $temporaryTotalsDao */
                if ($temporaryTotalsDao->hasRecords($this->loadId)) {
                    $next($job);
                }
            },
        ];
    }
}
