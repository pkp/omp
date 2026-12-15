<?php

/**
 * @file classes/migration/upgrade/v3_5_0/I13000_UsageStatsIndexes.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class I13000_UsageStatsIndexes
 *
 * @brief Extend the unique clicks indexes also in the OMP title temporary tables.
 *  The indexes of the metrics tables, incl. metrics_series, are added by the parent class.
 */

namespace APP\migration\upgrade\v3_5_0;

class I13000_UsageStatsIndexes extends \PKP\migration\upgrade\v3_5_0\I13000_UsageStatsIndexes
{
    protected array $uniqueClicksTables = [
        'usage_stats_unique_item_investigations_temporary_records' => 'usii',
        'usage_stats_unique_item_requests_temporary_records' => 'usir',
        'usage_stats_unique_title_investigations_temporary_records' => 'usti',
        'usage_stats_unique_title_requests_temporary_records' => 'ustr',
    ];
}
