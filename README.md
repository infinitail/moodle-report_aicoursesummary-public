# moodle-report_aicoursesummary

AI Course Summary is a Moodle report plugin that analyzes quiz performance and generates AI-based feedback summaries per student.

This plugin is designed to work in asynchronous stages so long-running AI processing can continue over multiple cron runs.

## What This Plugin Does

The plugin provides a course-level workflow:

1. Select target quizzes in a course.
2. Configure prompt templates for question analysis and student feedback.
3. Create a summary job.
4. Run background tasks that:
	 - collect question and score data,
	 - generate per-question explanations via `generate_text`,
	 - build per-student prompts,
	 - generate final per-student feedback text.
5. View generated results in report pages.

## Requirements

- Moodle 4.5 or later.
- At least one **enabled AI provider** that supports `core_ai\\aiactions\\generate_text`.
- Cron execution enabled in Moodle (required for scheduled query task processing).

## Installation

Install into `report/aicoursesummary`:

```bash
cd /path/to/moodle
git clone git@github.com:infinitail/moodle-report_aicoursesummary-public.git report/aicoursesummary
```

Then complete standard Moodle plugin installation from Site administration.

## Access and Capabilities

Defined in `db/access.php`:

- `report/aicoursesummary:manage`
	- Create and manage summary jobs.
	- Typical: teacher, manager.
- `report/aicoursesummary:viewall`
	- View report list/details.
	- Typical: teacher, editingteacher, manager.
- `report/aicoursesummary:view`
	- User-context read capability (currently limited use in this workflow).

## Runtime Architecture

Processing is split into two background task layers:

1. **Adhoc task**: `report_aicoursesummary\\task\\deploy`
	 - Queued when a new summary is created.
	 - Executes data preparation stages.

2. **Scheduled task**: `report_aicoursesummary\\task\\query`
	 - Configured in `db/tasks.php` to run every minute.
	 - Executes AI generation stages incrementally.

## End-to-End Flow

### 1) Entry and list page

- `course.php` shows summary jobs for a course.
- Before listing, it validates that at least one enabled AI provider supports `generate_text` via `classes/ai_provider_guard.php`.
- If no suitable provider exists, the page throws `providernotconfigured`.

### 2) Target selection

- `select_quizzes.php` lets instructors choose report target quizzes.
- `summary_setting.php` collects prompt templates:
	- question prompt introduction,
	- student prompt introduction,
	- loop section for each question.

### 3) Job creation

- `create_task.php` inserts one row into `report_aicoursesummary_summaries` with `STATUS_PRE_DEPLOY`.
- It blocks creating a new job if another summary in the same course is still in progress (`status < 90`).
- It then queues the adhoc deploy task.

### 4) Deploy phase (adhoc)

`classes/task/deploy.php` calls:

- `deploy_question_process`
	- Expands selected quizzes/questions.
	- Stores question records and base prompts.
	- Moves status to `STATUS_QUESTION_DEPLOYED`.

- `deploy_user_process`
	- Collects enrolled users and score snapshots.
	- Stores user query base data.
	- Moves status to `STATUS_QUESTION_QUERYING`.

### 5) Query phase (scheduled)

`classes/task/query.php` executes every minute and uses cooperative, resumable processing:

- Checks provider readiness with `ai_provider_guard`.
	- If unavailable: logs via `mtrace` and exits without failing the task run.
- Uses per-run limits:
	- time slice: 60 seconds,
	- batch size: 50 records per step.
- Runs stages in order:
	1. `query_question_process`
	2. `build_user_prompt`
	3. `query_user_process`

If time budget is reached, it soft-stops and resumes on next cron run.

## Resumable Behavior and Error Policy

The query processes are intentionally resumable:

- They only fetch unresolved records (`questionunveil IS NULL` / `airesponse IS NULL`).
- They process in batches.
- They return early on deadline instead of hard-failing.

Expected `core_ai\\exception\\*` errors are treated as operational/transient:

- logged with `mtrace`,
- not escalated as fatal task failure,
- unresolved items are retried in later runs.

Unexpected exceptions are re-thrown so real defects still surface as task failures.

## Status Model

Status constants are defined in `classes/variables_trait.php`.

Main path:

1. `STATUS_PRE_DEPLOY` (1)
2. `STATUS_QUESTION_DEPLOYED` (11)
3. `STATUS_QUESTION_QUERYING` (21)
4. `STATUS_USER_QUERY_DEPLOYING` (41)
5. `STATUS_USER_QUERYING` (51)
6. `STATUS_QUERY_COMPLETED` (91)

Additional constants exist for future/extended workflows (`PUBLISHED`, `CANCELLED`, `ABORTED`).

## Report Pages

- `course.php`
	- summary list and progress indicator.
- `summary.php`
	- selected quiz modules and per-user generated summary text.
- `qdetail.php` / `udetail.php`
	- detailed prompt/response inspection pages.

## Operational Notes

- Keep cron healthy; query processing progresses per cron execution.
- Large courses are expected to complete over multiple task runs.
- This plugin currently processes one in-progress summary per course flow and advances by status.
- If AI provider configuration changes during processing, runs may pause until provider readiness returns.

## Troubleshooting

- "AI provider is not configured"
	- Ensure at least one enabled provider supports `generate_text` in Moodle AI settings.
- Summary appears stuck in querying status
	- Verify cron is running.
	- Check scheduled task logs for `mtrace` soft-stop messages and provider-related messages.
- No new summary can be created
	- Another summary for the same course is still in progress (`status < 90`).

## Privacy

Current metadata string states no additional personal data storage by the plugin itself, but generated summary content and query artifacts are persisted in plugin tables. Review local policy requirements before production use.
