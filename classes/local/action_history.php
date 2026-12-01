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
 * The stored history of this provider's own AI actions.
 *
 * Every processed action writes one row into core's ai_action_register (who, where, when, model, tokens) and one
 * row with the content (prompt, response) into the action's own table. Core's privacy provider only knows core's
 * action tables, so this class maps this provider's own actions to their tables and clears their content.
 *
 * Rows are found through ai_action_register, filtered by this provider's name and action names: the register keeps
 * only the action's short name, which another plugin could also use.
 *
 * Content is cleared, not deleted: the register row and the token counts stay for the AI usage report, the same
 * way core's privacy provider handles its own action tables (Wunderbyte-GmbH/Wunderbyte-GmbH#2585).
 *
 * @package    aiprovider_wunderbyte
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class action_history {
    /** @var string The provider name stored in ai_action_register.provider. */
    public const PROVIDER = 'aiprovider_wunderbyte';

    /** @var array<string, string> Action name (ai_action_register.actionname) => table holding its content. */
    public const ACTION_TABLES = [
        'generate_agent_reply' => 'ai_action_generate_agent_reply',
        'generate_content' => 'ai_action_generate_content',
        'generate_embeddings' => 'ai_action_generate_embeddings',
        'planner_construct' => 'ai_action_planner_decide',
        'planner_decide' => 'ai_action_planner_decide',
    ];

    /** @var array<string, string[]> Table => columns holding the request and response content. */
    public const CONTENT_FIELDS = [
        'ai_action_generate_agent_reply' => ['prompt', 'responseid', 'fingerprint', 'generatedcontent'],
        'ai_action_generate_content' => ['prompt', 'responseid', 'fingerprint', 'generatedcontent'],
        'ai_action_generate_embeddings' => ['inputtext', 'responseid', 'embedding'],
        'ai_action_planner_decide' => ['prompt', 'responseid', 'fingerprint', 'generatedcontent'],
    ];

    /** @var int Ids updated per statement. */
    private const BATCH_SIZE = 500;

    /**
     * Return the distinct content tables.
     *
     * @return string[]
     */
    public static function tables(): array {
        return array_keys(self::CONTENT_FIELDS);
    }

    /**
     * Return the action names whose content is stored in the given table.
     *
     * @param string $table
     * @return string[]
     */
    public static function action_names(string $table): array {
        return array_keys(array_filter(self::ACTION_TABLES, fn(string $t): bool => $t === $table));
    }

    /**
     * Build the FROM and WHERE part that joins ai_action_register (alias aar) to a content table (alias t).
     *
     * @param string $table Content table.
     * @param string $where Extra condition on aar or t, without leading AND. Empty for none.
     * @param array $params Parameters of $where.
     * @return array{0: string, 1: array} SQL starting with FROM, and its parameters.
     */
    public static function from_sql(string $table, string $where, array $params): array {
        global $DB;

        [$insql, $inparams] = $DB->get_in_or_equal(self::action_names($table), SQL_PARAMS_NAMED, 'wbaction');
        $sql = "FROM {ai_action_register} aar
                JOIN {{$table}} t ON t.id = aar.actionid
               WHERE aar.provider = :wbprovider
                 AND aar.actionname {$insql}";
        if ($where !== '') {
            $sql .= " AND ({$where})";
        }

        return [$sql, ['wbprovider' => self::PROVIDER] + $inparams + $params];
    }

    /**
     * Clear the content of every action row matching a condition, in all content tables.
     *
     * @param string $where Condition on aar or t, without leading AND. Empty for all rows.
     * @param array $params Parameters of $where.
     * @return int Number of action rows cleared.
     */
    public static function clear_content_where(string $where, array $params): int {
        global $DB;

        $cleared = 0;
        foreach (self::tables() as $table) {
            [$from, $fromparams] = self::from_sql($table, $where, $params);
            $ids = $DB->get_fieldset_sql("SELECT DISTINCT t.id {$from}", $fromparams);
            $cleared += self::clear_content($table, array_map('intval', $ids));
        }

        return $cleared;
    }

    /**
     * Set the content columns of the given rows to null.
     *
     * @param string $table Content table.
     * @param int[] $ids Row ids in that table.
     * @return int Number of rows cleared.
     */
    public static function clear_content(string $table, array $ids): int {
        global $DB;

        if (empty($ids)) {
            return 0;
        }

        $set = implode(', ', array_map(fn(string $field): string => "{$field} = NULL", self::CONTENT_FIELDS[$table]));
        foreach (array_chunk($ids, self::BATCH_SIZE) as $chunk) {
            [$insql, $inparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'wbid');
            $DB->execute("UPDATE {{$table}} SET {$set} WHERE id {$insql}", $inparams);
        }

        return count($ids);
    }
}
