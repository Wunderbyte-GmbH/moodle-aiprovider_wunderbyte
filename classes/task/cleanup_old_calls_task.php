<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace aiprovider_wunderbyte\task;

use aiprovider_wunderbyte\local\call_retention;

/**
 * Empty the requests and answers of the provider's actions once they are older than the retention period.
 *
 * @package    aiprovider_wunderbyte
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cleanup_old_calls_task extends \core\task\scheduled_task {
    #[\Override]
    public function get_name(): string {
        return get_string('task_cleanup_old_calls', 'aiprovider_wunderbyte');
    }

    #[\Override]
    public function execute(): void {
        $days = call_retention::days();
        if ($days === 0) {
            mtrace('Requests and answers of the AI provider are kept forever (retention: 0 days).');
            return;
        }

        $emptied = call_retention::empty_calls_before(time() - $days * DAYSECS);
        mtrace("Emptied the request and the answer of $emptied AI calls older than $days days.");
    }
}
