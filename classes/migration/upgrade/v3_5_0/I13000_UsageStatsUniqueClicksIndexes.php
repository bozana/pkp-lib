<?php

/**
 * @file classes/migration/upgrade/v3_5_0/I13000_UsageStatsUniqueClicksIndexes.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class I13000_UsageStatsUniqueClicksIndexes
 *
 * @brief Extend the indexes used to find the unique clicks in the usage stats temporary tables
 *  by the submission and the date. Without them, every row of a visitor (IP + user agent)
 *  is compared with all other rows of that visitor in the context, which takes hours for
 *  crawlers with many rows.
 *  The temporary tables only contain the log files being processed, so the migration is fast.
 */

namespace PKP\migration\upgrade\v3_5_0;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use PKP\install\DowngradeNotSupportedException;
use PKP\migration\Migration;

class I13000_UsageStatsUniqueClicksIndexes extends Migration
{
    /** Table name => index prefix */
    protected array $tables = [
        'usage_stats_unique_item_investigations_temporary_records' => 'usii',
        'usage_stats_unique_item_requests_temporary_records' => 'usir',
    ];

    public function up(): void
    {
        foreach ($this->tables as $tableName => $prefix) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName, $prefix) {
                if (Schema::hasIndex($tableName, "{$prefix}_load_id_context_id_ip_ua")) {
                    $table->dropIndex("{$prefix}_load_id_context_id_ip_ua");
                }
                if (!Schema::hasIndex($tableName, "{$prefix}_load_id_context_id_ip_ua_submission_id_date")) {
                    $table->index(['load_id', 'context_id', 'ip', 'user_agent', 'submission_id', 'date'], "{$prefix}_load_id_context_id_ip_ua_submission_id_date");
                }
            });
        }
    }

    public function down(): void
    {
        throw new DowngradeNotSupportedException();
    }
}
