<?php

/**
 * @file jobs/statistics/UsageStatsJob.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class UsageStatsJob
 *
 * @ingroup jobs
 *
 * @brief Base class for the jobs of the usage stats job chain that processes the log files.
 */

namespace PKP\jobs\statistics;

use PKP\jobs\BaseJob;

abstract class UsageStatsJob extends BaseJob
{
    /**
     * A timed-out query keeps running in the database: fail the job and stop the chain
     * instead of starting the same query again next to it.
     */
    public bool $failOnTimeout = true;
}
