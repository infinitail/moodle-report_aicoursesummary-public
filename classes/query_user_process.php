<?php

namespace report_aicoursesummary;

require_once __DIR__.'/variables_trait.php';

class query_user_process 
{
    use variables_trait;

    public function perform(int $deadline, int $batchsize = 50): bool
    {
        global $DB;

        $systemcontext = \context_system::instance();
        $manager = \core\di::get(\core_ai\manager::class);

        $summary = $DB->get_record(self::TABLE_SUMMARY, ['status' => self::STATUS_USER_QUERYING], '*', IGNORE_MULTIPLE);
        if ($summary === false) {
            return true;
        }
        $queries = $DB->get_records_select(
            self::TABLE_USER,
            'coursesummary = :coursesummary AND airesponse IS NULL',
            ['coursesummary' => $summary->id],
            'id ASC',
            '*',
            0,
            $batchsize
        );

        if (empty($queries)) {
            $success = $DB->update_record(self::TABLE_SUMMARY, ['id' => $summary->id, 'status' => self::STATUS_QUERY_COMPLETED]);
            return $success;
        }

        foreach ($queries as $query) {
            if (time() >= $deadline) {
                mtrace('User query soft stop: budget reached.');
                return false;
            }

            mtrace('Processing query ID: ' . $query->id);

            // Prepare the action.
            $action = new \core_ai\aiactions\generate_text(
                contextid: $systemcontext->id,
                userid: $summary->owner,
                prompttext: $query->aiprompt
            );
            
            try {
                // Send the action to the AI manager.
                $response = $manager->process_action($action);
            } catch (\Throwable $e) {
                if ($this->is_expected_ai_exception($e)) {
                    mtrace('User query expected AI error: ' . $e->getMessage());
                    continue;
                }
                throw $e;
            }

            //echo '<pre>RESPONSE: '; var_dump($response); echo '</pre>';
            $responsedata = (object) $response->get_response_data();
            //echo '<pre>RESPONSE: '; var_dump($responsedata); echo '</pre>';die();

            if (empty($responsedata->generatedcontent)) {
                mtrace('User query skipped: empty response for query ID ' . $query->id);
                continue;
            }

            $update = [
                'id' => $query->id,
                'airesponse' => $responsedata->generatedcontent,
                'responseid' => $responsedata->id ?? null,
                'dateresponded' => time(),
            ];

            $DB->update_record(self::TABLE_USER, $update);
        }

        $remaining = $DB->record_exists_select(
            self::TABLE_USER,
            'coursesummary = :coursesummary AND airesponse IS NULL',
            ['coursesummary' => $summary->id]
        );

        if ($remaining) {
            return false;
        }

        $success = $DB->update_record(self::TABLE_SUMMARY, ['id' => $summary->id, 'status' => self::STATUS_QUERY_COMPLETED]);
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