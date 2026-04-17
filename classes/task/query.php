<?php

namespace report_aicoursesummary\task;

require_once __DIR__.'/../ai_provider_guard.php';
require_once __DIR__.'/../query_question_process.php';
require_once __DIR__.'/../build_user_prompt.php';
require_once __DIR__.'/../query_user_process.php';

/**
 * Scheduled task
 */
class query extends \core\task\scheduled_task {
    /** @var int Per-run execution budget in seconds. */
    private const TIME_SLICE_SECONDS = 60;

    /** @var int Max records processed per step in one run. */
    private const BATCH_SIZE = 50;

    /**
     * Define Scheduled task name
     */
    public function get_name(){
        return get_string('querytask', 'report_aicoursesummary');
    }

    public function execute() {
        global $CFG, $DB;

        mtrace('Query task started');

        if (!\report_aicoursesummary\ai_provider_guard::has_enabled_generate_text_provider()) {
            mtrace('Skipping query task: no enabled provider supports generate_text.');
            return;
        }

        $deadline = time() + self::TIME_SLICE_SECONDS;

        mtrace('Start question query');
        $questionquery = new \report_aicoursesummary\query_question_process;
        $questionquerydone = $questionquery->perform($deadline, self::BATCH_SIZE);
        mtrace('Question query finished');

        if (!$questionquerydone || time() >= $deadline) {
            mtrace('Query task soft-stopped after question query step.');
            return;
        }

        mtrace('Start build user query');
        $buildprompt = new \report_aicoursesummary\build_user_prompt;
        $buildprompt->perform();
        mtrace('Build user query finished');

        if (time() >= $deadline) {
            mtrace('Query task soft-stopped after build user query step.');
            return;
        }

        mtrace('Start user query');
        $userquery = new \report_aicoursesummary\query_user_process;
        $userquerydone = $userquery->perform($deadline, self::BATCH_SIZE);
        mtrace('User query finished');

        if (!$userquerydone || time() >= $deadline) {
            mtrace('Query task soft-stopped after user query step.');
            return;
        }

        mtrace('Query task finished');
    }
}