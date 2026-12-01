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
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;

/**
 * The privacy provider finds, exports and clears the content of this provider's own action tables
 * (Wunderbyte-GmbH/Wunderbyte-GmbH#2585).
 *
 * @package    aiprovider_wunderbyte
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \aiprovider_wunderbyte\privacy\provider
 * @covers     \aiprovider_wunderbyte\local\action_history
 */
final class provider_test extends provider_testcase {
    /**
     * Store one action like core_ai's manager does: a content row plus its ai_action_register row.
     *
     * @param string $actionname Action name as stored in ai_action_register.
     * @param int $userid
     * @param int $contextid
     * @param string $provider Provider name as stored in ai_action_register.
     * @return int Id of the content row.
     */
    private function store_action(
        string $actionname,
        int $userid,
        int $contextid,
        string $provider = action_history::PROVIDER
    ): int {
        global $DB;

        $table = action_history::ACTION_TABLES[$actionname];
        if ($table === 'ai_action_generate_embeddings') {
            $content = ['inputtext' => "input {$userid}", 'responseid' => 'r', 'embedding' => '[0.1]', 'dimensions' => 1];
        } else {
            $content = [
                'prompt' => "prompt {$userid}",
                'responseid' => 'r',
                'fingerprint' => 'f',
                'generatedcontent' => "reply {$userid}",
            ];
        }
        $actionid = (int)$DB->insert_record($table, (object)$content);
        $DB->insert_record('ai_action_register', (object)[
            'actionname' => $actionname,
            'actionid' => $actionid,
            'success' => 1,
            'userid' => $userid,
            'contextid' => $contextid,
            'provider' => $provider,
            'timecreated' => time(),
            'timecompleted' => time(),
            'model' => 'model',
            'prompttokens' => 10,
            'completiontokens' => 5,
        ]);

        return $actionid;
    }

    /**
     * Whether the content of a stored action is still there.
     *
     * @param string $actionname
     * @param int $actionid
     * @return bool
     */
    private function has_content(string $actionname, int $actionid): bool {
        global $DB;

        $table = action_history::ACTION_TABLES[$actionname];
        $field = action_history::CONTENT_FIELDS[$table][0];
        return $DB->get_field($table, $field, ['id' => $actionid]) !== null;
    }

    /**
     * Two users with actions in two courses, plus a row of another provider using the same action name.
     *
     * @return array
     */
    private function create_fixture(): array {
        $gen = $this->getDataGenerator();
        $user1 = $gen->create_user();
        $user2 = $gen->create_user();
        $ctx1 = \context_course::instance($gen->create_course()->id);
        $ctx2 = \context_course::instance($gen->create_course()->id);

        return [
            'user1' => (int)$user1->id,
            'user2' => (int)$user2->id,
            'ctx1' => $ctx1,
            'ctx2' => $ctx2,
            'u1decide' => $this->store_action('planner_decide', (int)$user1->id, $ctx1->id),
            'u1construct' => $this->store_action('planner_construct', (int)$user1->id, $ctx1->id),
            'u1reply' => $this->store_action('generate_agent_reply', (int)$user1->id, $ctx1->id),
            'u1content' => $this->store_action('generate_content', (int)$user1->id, $ctx1->id),
            'u1embed' => $this->store_action('generate_embeddings', (int)$user1->id, $ctx1->id),
            'u1reply2' => $this->store_action('generate_agent_reply', (int)$user1->id, $ctx2->id),
            'u2reply' => $this->store_action('generate_agent_reply', (int)$user2->id, $ctx1->id),
            'otherembed' => $this->store_action('generate_embeddings', (int)$user1->id, $ctx1->id, 'aiprovider_other'),
        ];
    }

    /**
     * The metadata declares every own action table.
     */
    public function test_metadata_declares_own_tables(): void {
        $collection = provider::get_metadata(new collection('aiprovider_wunderbyte'));

        $names = array_map(fn($item) => $item->get_name(), $collection->get_collection());
        foreach (action_history::tables() as $table) {
            $this->assertContains($table, $names);
        }
    }

    /**
     * Every own action of the provider is mapped to an existing content table with existing content columns.
     */
    public function test_every_own_action_is_mapped(): void {
        global $DB;
        $this->resetAfterTest();

        $dbman = $DB->get_manager();
        foreach (\aiprovider_wunderbyte\provider::get_action_list() as $actionclass) {
            if (!str_starts_with($actionclass, 'aiprovider_wunderbyte\\')) {
                continue;
            }
            $name = $actionclass::get_basename();
            $this->assertArrayHasKey($name, action_history::ACTION_TABLES, "Action {$name} has no content table.");
            $table = action_history::ACTION_TABLES[$name];
            $this->assertTrue($dbman->table_exists($table));
            foreach (action_history::CONTENT_FIELDS[$table] as $field) {
                $this->assertTrue($dbman->field_exists($table, $field), "{$table}.{$field} is missing.");
            }
        }
    }

    /**
     * The contexts of a user are the contexts of their own actions; another provider's row does not count.
     */
    public function test_get_contexts_for_userid(): void {
        $this->resetAfterTest();
        $f = $this->create_fixture();
        $ctx3 = \context_course::instance($this->getDataGenerator()->create_course()->id);
        $this->store_action('generate_embeddings', $f['user2'], $ctx3->id, 'aiprovider_other');

        $user1contexts = provider::get_contexts_for_userid($f['user1'])->get_contextids();
        $user2contexts = provider::get_contexts_for_userid($f['user2'])->get_contextids();

        $this->assertEqualsCanonicalizing([$f['ctx1']->id, $f['ctx2']->id], array_map('intval', $user1contexts));
        $this->assertEqualsCanonicalizing([$f['ctx1']->id], array_map('intval', $user2contexts));
    }

    /**
     * The users in a context are the users with own actions there.
     */
    public function test_get_users_in_context(): void {
        $this->resetAfterTest();
        $f = $this->create_fixture();

        $userlist = new userlist($f['ctx1'], 'aiprovider_wunderbyte');
        provider::get_users_in_context($userlist);
        $this->assertEqualsCanonicalizing([$f['user1'], $f['user2']], array_map('intval', $userlist->get_userids()));

        $userlist = new userlist($f['ctx2'], 'aiprovider_wunderbyte');
        provider::get_users_in_context($userlist);
        $this->assertEqualsCanonicalizing([$f['user1']], array_map('intval', $userlist->get_userids()));
    }

    /**
     * The export contains the user's own actions of the approved context only.
     */
    public function test_export_user_data(): void {
        global $DB;
        $this->resetAfterTest();
        $f = $this->create_fixture();

        $user1 = \core_user::get_user($f['user1']);
        provider::export_user_data(new approved_contextlist($user1, 'aiprovider_wunderbyte', [$f['ctx1']->id]));

        $writer = writer::with_context($f['ctx1']);
        $registers = $DB->get_records('ai_action_register', ['contextid' => $f['ctx1']->id]);
        $exported = 0;
        foreach ($registers as $register) {
            $path = provider::export_path($register->actionname, (int)$register->timecreated, (int)$register->id);
            $data = $writer->get_data($path);
            $own = (int)$register->userid === $f['user1'] && $register->provider === action_history::PROVIDER;
            if (!$own) {
                $this->assertEmpty($data, 'Only the own actions of the user are exported.');
                continue;
            }
            $exported++;
            $this->assertSame($register->actionname, $data->actionname);
            $field = $register->actionname === 'generate_embeddings' ? 'inputtext' : 'prompt';
            $this->assertNotEmpty($data->{$field});
        }
        $this->assertSame(5, $exported);
        $this->assertFalse(writer::with_context($f['ctx2'])->has_any_data(), 'Context 2 was not approved.');
    }

    /**
     * Deleting a user's data clears the content of their actions in the approved contexts only.
     */
    public function test_delete_data_for_user(): void {
        global $DB;
        $this->resetAfterTest();
        $f = $this->create_fixture();

        $user1 = \core_user::get_user($f['user1']);
        provider::delete_data_for_user(new approved_contextlist($user1, 'aiprovider_wunderbyte', [$f['ctx1']->id]));

        $user1actions = [
            'decide' => 'planner_decide',
            'construct' => 'planner_construct',
            'reply' => 'generate_agent_reply',
            'content' => 'generate_content',
            'embed' => 'generate_embeddings',
        ];
        foreach ($user1actions as $key => $actionname) {
            $this->assertFalse($this->has_content($actionname, $f['u1' . $key]), "{$actionname} is cleared.");
        }
        $this->assertNull($DB->get_field('ai_action_generate_embeddings', 'embedding', ['id' => $f['u1embed']]));
        $this->assertTrue($this->has_content('generate_agent_reply', $f['u1reply2']), 'Other context untouched.');
        $this->assertTrue($this->has_content('generate_agent_reply', $f['u2reply']), 'Other user untouched.');
        $this->assertTrue($this->has_content('generate_embeddings', $f['otherembed']), 'Other provider untouched.');
        // The register rows stay for the usage report.
        $this->assertSame(8, $DB->count_records('ai_action_register'));
        $tokens = $DB->get_field('ai_action_register', 'prompttokens', [
            'actionname' => 'planner_decide',
            'actionid' => $f['u1decide'],
        ]);
        $this->assertSame(10, (int)$tokens);
    }

    /**
     * Deleting a set of users in a context clears only their actions there.
     */
    public function test_delete_data_for_users(): void {
        $this->resetAfterTest();
        $f = $this->create_fixture();

        provider::delete_data_for_users(new approved_userlist($f['ctx1'], 'aiprovider_wunderbyte', [$f['user2']]));

        $this->assertFalse($this->has_content('generate_agent_reply', $f['u2reply']));
        $this->assertTrue($this->has_content('generate_agent_reply', $f['u1reply']));
        $this->assertTrue($this->has_content('planner_decide', $f['u1decide']));
    }

    /**
     * Deleting a context clears every own action there, of all users.
     */
    public function test_delete_data_for_all_users_in_context(): void {
        $this->resetAfterTest();
        $f = $this->create_fixture();

        provider::delete_data_for_all_users_in_context($f['ctx1']);

        $this->assertFalse($this->has_content('generate_agent_reply', $f['u1reply']));
        $this->assertFalse($this->has_content('generate_agent_reply', $f['u2reply']));
        $this->assertFalse($this->has_content('planner_decide', $f['u1decide']));
        $this->assertTrue($this->has_content('generate_agent_reply', $f['u1reply2']), 'Other context untouched.');
        $this->assertTrue($this->has_content('generate_embeddings', $f['otherembed']), 'Other provider untouched.');
    }
}
