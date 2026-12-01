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

namespace aiprovider_wunderbyte\privacy;

use aiprovider_wunderbyte\local\action_history;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy provider for the Wunderbyte AI provider.
 *
 * Core's privacy provider covers ai_action_register and core's own action tables. This provider covers the content
 * tables of this provider's own actions (prompts and responses), found through ai_action_register. Deleting clears
 * the content and keeps the register row, as core does for its own action tables
 * (Wunderbyte-GmbH/Wunderbyte-GmbH#2585).
 *
 * @package    aiprovider_wunderbyte
 * @copyright  2024 Matt Porritt <matt.porritt@moodle.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    #[\Override]
    public static function get_metadata(collection $collection): collection {
        foreach (action_history::CONTENT_FIELDS as $table => $fields) {
            $fieldstrings = [];
            foreach ($fields as $field) {
                $fieldstrings[$field] = "privacy:metadata:{$table}:{$field}";
            }
            $collection->add_database_table($table, $fieldstrings, "privacy:metadata:{$table}");
        }

        $collection->add_external_location_link('aiprovider_wunderbyte', [
            'prompttext' => 'privacy:metadata:aiprovider_wunderbyte:prompttext',
            'model' => 'privacy:metadata:aiprovider_wunderbyte:model',
            'moodle_site' => 'privacy:metadata:aiprovider_wunderbyte:moodle_site',
            'numberimages' => 'privacy:metadata:aiprovider_wunderbyte:numberimages',
            'responseformat' => 'privacy:metadata:aiprovider_wunderbyte:responseformat',
        ], 'privacy:metadata:aiprovider_wunderbyte:externalpurpose');
        return $collection;
    }

    #[\Override]
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        foreach (action_history::tables() as $table) {
            [$from, $params] = action_history::from_sql($table, 'aar.userid = :userid', ['userid' => $userid]);
            $contextlist->add_from_sql("SELECT DISTINCT aar.contextid {$from}", $params);
        }

        return $contextlist;
    }

    #[\Override]
    public static function get_users_in_context(userlist $userlist) {
        $contextid = $userlist->get_context()->id;
        foreach (action_history::tables() as $table) {
            [$from, $params] = action_history::from_sql($table, 'aar.contextid = :contextid', ['contextid' => $contextid]);
            $userlist->add_from_sql('userid', "SELECT DISTINCT aar.userid {$from}", $params);
        }
    }

    #[\Override]
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;

        $userid = (int)$contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            foreach (action_history::CONTENT_FIELDS as $table => $fields) {
                [$from, $params] = action_history::from_sql(
                    $table,
                    'aar.userid = :userid AND aar.contextid = :contextid',
                    ['userid' => $userid, 'contextid' => $context->id]
                );
                $contentfields = implode(', ', array_map(fn(string $field): string => "t.{$field}", $fields));
                $sql = "SELECT aar.id AS registerid, aar.actionname, aar.success, aar.timecreated, aar.timecompleted,
                               aar.model, aar.prompttokens, aar.completiontokens, {$contentfields}
                        {$from}
                      ORDER BY aar.timecreated, aar.id";
                $rows = $DB->get_recordset_sql($sql, $params);
                foreach ($rows as $row) {
                    $details = (object)[
                        'actionname' => $row->actionname,
                        'model' => $row->model,
                        'success' => transform::yesno($row->success),
                        'prompttokens' => $row->prompttokens,
                        'completiontokens' => $row->completiontokens,
                        'timecreated' => transform::datetime($row->timecreated),
                        'timecompleted' => $row->timecompleted ? transform::datetime($row->timecompleted) : null,
                    ];
                    foreach ($fields as $field) {
                        $details->{$field} = $row->{$field};
                    }
                    writer::with_context($context)->export_data(
                        self::export_path($row->actionname, (int)$row->timecreated, (int)$row->registerid),
                        $details
                    );
                }
                $rows->close();
            }
        }
    }

    /**
     * The export folder of one action: one folder per action, so two actions in the same second never collide.
     *
     * @param string $actionname
     * @param int $timecreated
     * @param int $registerid Id of the ai_action_register row.
     * @return string[]
     */
    public static function export_path(string $actionname, int $timecreated, int $registerid): array {
        return [
            get_string('ai', 'core_ai'),
            get_string('action_' . $actionname, 'aiprovider_wunderbyte'),
            date('c', $timecreated) . ' ' . $registerid,
        ];
    }

    #[\Override]
    public static function delete_data_for_all_users_in_context(\context $context) {
        action_history::clear_content_where('aar.contextid = :contextid', ['contextid' => $context->id]);
    }

    /**
     * Delete multiple users within a single context.
     *
     * @param approved_userlist $userlist The approved context and user information to delete information for.
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        global $DB;

        $userids = $userlist->get_userids();
        if (empty($userids)) {
            return;
        }
        [$insql, $inparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'wbuser');
        action_history::clear_content_where(
            "aar.contextid = :contextid AND aar.userid {$insql}",
            ['contextid' => $userlist->get_context()->id] + $inparams
        );
    }

    #[\Override]
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        $userid = (int)$contextlist->get_user()->id;
        foreach ($contextlist->get_contextids() as $contextid) {
            action_history::clear_content_where(
                'aar.contextid = :contextid AND aar.userid = :userid',
                ['contextid' => (int)$contextid, 'userid' => $userid]
            );
        }
    }
}
