<?php

/**
 * @file jobs/statistics/DeleteCompiledDailyMetrics.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class DeleteCompiledDailyMetrics
 *
 * @ingroup jobs
 *
 * @brief Delete the daily geo and COUNTER usage stats of a month, if they should not be kept,
 *  but only if the monthly usage stats were compiled from exactly these daily usage stats.
 *  Otherwise they are needed to compile the monthly usage stats again, e.g. after a failed CompileMonthlyMetrics.
 */

namespace PKP\jobs\statistics;

use PKP\site\Site;

class DeleteCompiledDailyMetrics extends UsageStatsJob
{
    public int $timeout = 600;

    /**
     * @param string $month In format YYYYMM
     */
    public function __construct(protected string $month, protected Site $site)
    {
        parent::__construct();
    }

    public function handle(): void
    {
        if ($this->site->getData('keepDailyUsageStats')) {
            return;
        }
        foreach (['geoStats' => 'geo', 'sushiStats' => 'COUNTER'] as $service => $name) {
            if (!app()->get($service)->deleteCompiledDailyMetrics($this->month)) {
                error_log("The daily {$name} usage stats of {$this->month} are not deleted, because the monthly usage stats were not compiled from them. Reprocess the month with lib/pkp/tools/reprocessUsageStatsMonth.php.");
            }
        }
    }
}
