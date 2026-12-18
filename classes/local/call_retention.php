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

namespace aiprovider_wunderbyte\local;

/**
 * How long the requests and answers of this provider's actions are kept.
 *
 * Every provider instance has the setting retentiondays in its form (see hook_listener). Moodle's AI subsystem records
 * the plugin in ai_action_register, not the instance, so a call cannot be matched to the instance that made it: the
 * shortest period of all instances applies. An instance with 0 sets no limit; an instance saved before the setting
 * existed counts with the default. Without any instance the default applies too, to the calls left from deleted
 * instances.
 *
 * An old call is emptied like a call of a user whose data is deleted through the privacy API (privacy\provider): the
 * request and the answer become empty, the row, its token counts and its register row stay.
 *
 * @package    aiprovider_wunderbyte
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class call_retention {
    /** @var int Days a call is kept when no instance sets a period. */
    public const DEFAULT_DAYS = 90;

    /** @var string The key of the setting in the configuration of a provider instance. */
    public const CONFIG_KEY = 'retentiondays';

    /**
     * The period that applies: the shortest one set in a provider instance of this plugin.
     *
     * @return int Days; 0 keeps the calls forever.
     */
    public static function days(): int {
        global $DB;

        $records = $DB->get_records('ai_providers', ['provider' => \aiprovider_wunderbyte\provider::class], 'id', 'id, config');
        if (!$records) {
            return self::DEFAULT_DAYS;
        }

        $limits = [];
        foreach ($records as $record) {
            $config = json_decode((string)$record->config, true);
            $value = is_array($config) ? ($config[self::CONFIG_KEY] ?? null) : null;
            $days = ($value === null || trim((string)$value) === '') ? self::DEFAULT_DAYS : max(0, (int)$value);
            if ($days > 0) {
                $limits[] = $days;
            }
        }
        return $limits ? min($limits) : 0;
    }

    /**
     * Empty the request and the answer of every call of this provider made before a time.
     *
     * Calls that are already empty are left out, so the daily run does not write the same rows again.
     *
     * @param int $before Unix time; calls registered before it are emptied.
     * @return int The number of calls emptied.
     */
    public static function empty_calls_before(int $before): int {
        global $DB;

        $emptied = 0;
        foreach (action_tables::by_action() as $actionname => $table) {
            $fields = action_tables::content_fields($actionname);
            $assignments = implode(', ', array_map(static fn(string $field): string => $field . " = ''", $fields));
            $hascontent = implode(' OR ', array_map(
                static fn(string $field): string => $DB->sql_isnotempty($table, $field, true, true),
                $fields,
            ));
            $where = "id IN (SELECT aar.actionid
                               FROM {ai_action_register} aar
                              WHERE aar.actionname = :actionname
                                    AND aar.provider = :provider
                                    AND aar.timecreated < :before)
                      AND ($hascontent)";
            $params = ['actionname' => $actionname, 'provider' => 'aiprovider_wunderbyte', 'before' => $before];

            $count = $DB->count_records_select($table, $where, $params);
            if ($count === 0) {
                continue;
            }
            $DB->execute("UPDATE {" . $table . "} SET $assignments WHERE $where", $params);
            $emptied += $count;
        }
        return $emptied;
    }
}
