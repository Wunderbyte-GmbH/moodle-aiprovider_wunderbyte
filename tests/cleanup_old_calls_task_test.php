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

namespace aiprovider_wunderbyte;

use aiprovider_wunderbyte\local\action_tables;
use aiprovider_wunderbyte\local\call_retention;
use aiprovider_wunderbyte\task\cleanup_old_calls_task;

/**
 * The provider does not keep the requests and answers of its actions forever.
 *
 * A daily task empties the request and the answer of every call that is older than the retention period set in the
 * provider instances (default 90 days, 0 = no limit). The row of the call, its token counts and its row in
 * ai_action_register stay, as when a user's data is deleted through the privacy API.
 *
 * @package    aiprovider_wunderbyte
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \aiprovider_wunderbyte\task\cleanup_old_calls_task
 * @covers     \aiprovider_wunderbyte\local\call_retention
 * @covers     \aiprovider_wunderbyte\hook_listener
 */
final class cleanup_old_calls_task_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Create an instance of this provider.
     *
     * @param int|null $retentiondays The retention period of the instance; null leaves the setting out, as in an
     *     instance saved before the setting existed.
     */
    private function create_instance(?int $retentiondays): void {
        $config = ['apikey' => '123'];
        if ($retentiondays !== null) {
            $config['retentiondays'] = $retentiondays;
        }
        \core\di::get(\core_ai\manager::class)->create_provider_instance(
            classname: '\aiprovider_wunderbyte\provider',
            name: 'instance ' . ($retentiondays ?? 'without setting'),
            config: $config,
        );
    }

    /**
     * Store one call of an action the way Moodle's AI subsystem does: the row of the action through the action's own
     * store() method, and the row that links it to the user and the context in ai_action_register.
     *
     * @param string $actionname Short action name.
     * @param int $daysago How many days ago the call was made.
     * @param string $provider The provider the register names.
     * @return \stdClass With actionid, table and actionname.
     */
    private function log_call(string $actionname, int $daysago, string $provider = 'aiprovider_wunderbyte'): \stdClass {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $context = \context_system::instance();
        $actionclass = '\\aiprovider_wunderbyte\\aiactions\\' . $actionname;
        $responseclass = '\\aiprovider_wunderbyte\\aiactions\\responses\\response_' . $actionname;
        $action = new $actionclass($context->id, (int)$user->id, "request of $actionname");
        $response = new $responseclass(success: true);
        $response->set_response_data([
            'id' => 'response id',
            'fingerprint' => 'fingerprint',
            'generatedcontent' => "answer of $actionname",
            'finishreason' => 'stop',
            'prompttokens' => 11,
            'completiontokens' => 7,
            'embedding' => [0.25, 0.5],
            'dimensions' => 2,
            'model' => 'test-model',
        ]);
        $actionid = $action->store($response);

        $time = time() - $daysago * DAYSECS;
        $register = [
            'actionname' => $actionname,
            'actionid' => $actionid,
            'success' => 1,
            'userid' => $user->id,
            'contextid' => $context->id,
            'provider' => $provider,
            'errorcode' => 0,
            'timecreated' => $time,
            'timecompleted' => $time,
            'model' => 'test-model',
            'prompttokens' => 11,
            'completiontokens' => 7,
            'courseid' => -1,
        ];
        // The register got more columns after Moodle 5.0; fill the ones this Moodle has.
        $register = array_intersect_key($register, $DB->get_columns('ai_action_register'));
        $DB->insert_record('ai_action_register', (object)$register);

        return (object)[
            'actionid' => $actionid,
            'table' => action_tables::by_action()[$actionname],
            'actionname' => $actionname,
        ];
    }

    /**
     * Whether the request and the answer of a call are still stored, all of them.
     *
     * @param \stdClass $call
     * @return bool
     */
    private function has_content(\stdClass $call): bool {
        global $DB;
        $row = $DB->get_record($call->table, ['id' => $call->actionid], '*', MUST_EXIST);
        foreach (action_tables::content_fields($call->actionname) as $field) {
            if ((string)$row->$field === '') {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether every content column of a call is empty.
     *
     * @param \stdClass $call
     * @return bool
     */
    private function is_emptied(\stdClass $call): bool {
        global $DB;
        $row = $DB->get_record($call->table, ['id' => $call->actionid], '*', MUST_EXIST);
        foreach (action_tables::content_fields($call->actionname) as $field) {
            if ((string)$row->$field !== '') {
                return false;
            }
        }
        return true;
    }

    /**
     * Run the task and swallow its output.
     */
    private function run_task(): void {
        ob_start();
        (new cleanup_old_calls_task())->execute();
        ob_end_clean();
    }

    /**
     * The plugin declares the task in db/tasks.php, and the task has a name.
     */
    public function test_the_task_is_declared(): void {
        $classes = array_map(
            static fn(\core\task\scheduled_task $task): string => get_class($task),
            \core\task\manager::load_default_scheduled_tasks_for_component('aiprovider_wunderbyte'),
        );
        $this->assertContains(cleanup_old_calls_task::class, $classes);
        $this->assertNotSame('', (new cleanup_old_calls_task())->get_name());
    }

    /**
     * A call older than the period loses its request and answer, for every action; a newer call keeps them. The row,
     * its token counts and its register row stay.
     */
    public function test_old_calls_are_emptied_and_recent_ones_kept(): void {
        global $DB;
        $this->create_instance(30);

        $old = [];
        $recent = [];
        foreach (array_keys(action_tables::by_action()) as $actionname) {
            $old[$actionname] = $this->log_call($actionname, 40);
            $recent[$actionname] = $this->log_call($actionname, 20);
        }
        $registerrows = $DB->count_records('ai_action_register');

        $this->run_task();

        foreach ($old as $actionname => $call) {
            $this->assertTrue($this->is_emptied($call), "old call of $actionname is emptied");
            $row = $DB->get_record($call->table, ['id' => $call->actionid], '*', MUST_EXIST);
            $this->assertEquals(11, $row->prompttokens, "token count of $actionname stays");
        }
        foreach ($recent as $actionname => $call) {
            $this->assertTrue($this->has_content($call), "recent call of $actionname keeps its content");
        }
        $this->assertSame($registerrows, $DB->count_records('ai_action_register'));
    }

    /**
     * An instance saved before the setting existed keeps the calls for 90 days.
     */
    public function test_an_instance_without_the_setting_keeps_90_days(): void {
        $this->create_instance(null);
        $old = $this->log_call('generate_content', 100);
        $recent = $this->log_call('generate_content', 80);

        $this->assertSame(call_retention::DEFAULT_DAYS, call_retention::days());
        $this->run_task();

        $this->assertTrue($this->is_emptied($old));
        $this->assertTrue($this->has_content($recent));
    }

    /**
     * Without any instance, calls left from a deleted instance are kept for 90 days.
     */
    public function test_without_an_instance_the_calls_are_kept_90_days(): void {
        $old = $this->log_call('generate_agent_reply', 100);
        $recent = $this->log_call('generate_agent_reply', 80);

        $this->run_task();

        $this->assertTrue($this->is_emptied($old));
        $this->assertTrue($this->has_content($recent));
    }

    /**
     * The register does not say which instance made a call, so the shortest period of all instances applies, and an
     * instance with 0 sets no limit of its own.
     */
    public function test_the_shortest_period_of_all_instances_applies(): void {
        $this->create_instance(0);
        $this->create_instance(60);
        $this->create_instance(30);
        $old = $this->log_call('planner_decide', 40);
        $recent = $this->log_call('planner_decide', 20);

        $this->assertSame(30, call_retention::days());
        $this->run_task();

        $this->assertTrue($this->is_emptied($old));
        $this->assertTrue($this->has_content($recent));
    }

    /**
     * When every instance has 0, the calls are kept forever.
     */
    public function test_zero_in_every_instance_keeps_the_calls(): void {
        $this->create_instance(0);
        $this->create_instance(0);
        $call = $this->log_call('generate_embeddings', 1000);

        $this->assertSame(0, call_retention::days());
        $this->run_task();

        $this->assertTrue($this->has_content($call));
    }

    /**
     * A register row of another provider is not a call of this provider, even when its action has the same short
     * name and its id points to a row of this provider's table.
     */
    public function test_a_call_registered_by_another_provider_is_not_touched(): void {
        $this->create_instance(30);
        $call = $this->log_call('generate_content', 400, 'aiprovider_other');

        $this->run_task();

        $this->assertTrue($this->has_content($call));
    }

    /**
     * The form of a provider instance has the setting, required, with 90 days for a new instance.
     */
    public function test_the_instance_form_has_the_setting(): void {
        global $CFG;
        require_once($CFG->libdir . '/formslib.php');
        $this->setAdminUser();

        $mform = new \MoodleQuickForm('aiprovider', 'post', '#');
        hook_listener::set_form_definition_for_aiprovider_wunderbyte(
            new \core_ai\hook\after_ai_provider_form_hook(mform: $mform, plugin: 'aiprovider_wunderbyte'),
        );

        $this->assertTrue($mform->elementExists('retentiondays'));
        $this->assertTrue($mform->isElementRequired('retentiondays'));
        $this->assertEquals(call_retention::DEFAULT_DAYS, $mform->getElement('retentiondays')->getValue());
    }
}
