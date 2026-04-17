<?php

namespace report_aicoursesummary;

require_once __DIR__.'/variables_trait.php';

class query_question_process 
{
    use variables_trait;

    public function perform(int $deadline, int $batchsize = 50): bool
    {
        global $DB;

        $systemcontext = \context_system::instance();
        $manager = \core\di::get(\core_ai\manager::class);

        // status = REPORT_AICOURSESUMMARY_QUESTION_QUERYING  の report_aicoursesummary_courses の行だけ取得する。
        $summary = $DB->get_record(self::TABLE_SUMMARY, ['status' => self::STATUS_QUESTION_QUERYING], '*', IGNORE_MULTIPLE);

        if ($summary === false) {
            // No summary in this phase for now; allow next task phase to run.
            return true;
        }

        // Load only unanswered questions in this run's batch.
        $questions = $DB->get_records_select(
            self::TABLE_QUESTION,
            'coursesummary = :coursesummary AND questionunveil IS NULL',
            ['coursesummary' => $summary->id],
            'id ASC',
            '*',
            0,
            $batchsize
        );

        if (empty($questions)) {
            $success = $DB->update_record(self::TABLE_SUMMARY, ['id' => $summary->id, 'status' => self::STATUS_USER_QUERY_DEPLOYING]);
            return $success;
        }

        foreach ($questions as $question) {
            if (time() >= $deadline) {
                mtrace('Question query soft stop: budget reached.');
                return false;
            }

            mtrace('Processing Question ID: ' . $question->id);

            // Prepare the action.
            $action = new \core_ai\aiactions\generate_text(
                contextid: $systemcontext->id,
                userid: $summary->owner,
                prompttext: $question->questionprompt,
            );

            try {
                // Send the action to the AI manager.
                $response = $manager->process_action($action);
            } catch (\Throwable $e) {
                if ($this->is_expected_ai_exception($e)) {
                    mtrace('Question query expected AI error: ' . $e->getMessage());
                    continue;
                }
                throw $e;
            }

            $responsedata = (object) $response->get_response_data();

            if (empty($responsedata->generatedcontent)) {
                mtrace('Question query skipped: empty response for question ID ' . $question->id);
                continue;
            }

            //if ($responsedata) {        // TODO: ADD check error case  
                $update = [
                    'id'             => $question->id,
                    'questionunveil' => $responsedata->generatedcontent,
                    'qresponseid'    => $responsedata->id ?? null,
                    'dateresponded'  => time(),
                ];

                $success = $DB->update_record(self::TABLE_QUESTION, $update);
            //}
        }

        $remaining = $DB->record_exists_select(
            self::TABLE_QUESTION,
            'coursesummary = :coursesummary AND questionunveil IS NULL',
            ['coursesummary' => $summary->id]
        );

        if ($remaining) {
            return false;
        }

        $success = $DB->update_record(self::TABLE_SUMMARY, ['id' => $summary->id, 'status' => self::STATUS_USER_QUERY_DEPLOYING]);

        return $success;
    }

    /**
     * Expected AI/service exceptions should not fail the whole scheduled task.
     *
     * @param \Throwable $exception
     * @return bool
     */
    private function is_expected_ai_exception(\Throwable $exception): bool
    {
        $classname = ltrim(get_class($exception), '\\');
        return strpos($classname, 'core_ai\\exception\\') === 0;
    }
}