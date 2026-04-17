<?php

namespace report_aicoursesummary;

/**
 * Guard helpers to check AI provider readiness for generate_text.
 */
class ai_provider_guard {
    /**
     * Returns true when at least one enabled provider supports generate_text.
     *
     * @return bool
     */
    public static function has_enabled_generate_text_provider(): bool {
        $actionclass = ltrim(\core_ai\aiactions\generate_text::class, '\\');

        try {
            /** @var \core_ai\manager $manager */
            $manager = \core\di::get(\core_ai\manager::class);
            $providersbyaction = $manager->get_providers_for_actions([$actionclass], true);
        } catch (\Throwable $e) {
            return false;
        }

        return !empty($providersbyaction[$actionclass]);
    }
}
