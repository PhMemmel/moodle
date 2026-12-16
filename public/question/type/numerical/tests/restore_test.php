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

namespace qtype_numerical;

/**
 * Unit tests for restore_qtype_numerical_plugin
 *
 * @package   qtype_numerical
 * @copyright 2025 onwards Catalyst IT EU {@link https://catalyst-eu.net}
 * @author    Mark Johnson <mark.johnson@catalyst-eu.net>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\restore_qtype_numerical_plugin::class)]
final class restore_test extends \advanced_testcase {
    /**
     * Duplicate a quiz containing a numerical question with no numerical record or numerical_options record.
     */
    public function test_restore_quiz_with_edited_questions(): void {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $this->resetAfterTest();
        $this->setAdminUser();

        // Create a course and a user with editing teacher capabilities.
        $generator = $this->getDataGenerator();
        $course1 = $generator->create_course();
        $qbank = $generator->get_plugin_generator('mod_qbank')->create_instance(['course' => $course1->id]);
        $context = \context_module::instance($qbank->cmid);
        $questiongenerator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $initialcount = $DB->count_records('question');

        // Create a question category.
        $cat = $questiongenerator->create_question_category(['contextid' => $context->id]);

        // Create a quiz containing a multichoice question from the qbank.
        $quiz = $this->getDataGenerator()->get_plugin_generator('mod_quiz')->create_instance(['course' => $course1->id]);
        $question = $questiongenerator->create_question('numerical', 'pi', ['category' => $cat->id]);
        quiz_add_quiz_question($question->id, $quiz);

        // Delete the numerical and numerical_options record, so we rely on defaults.
        $DB->delete_records('question_numerical', ['question' => $question->id]);
        $DB->delete_records('question_numerical_options', ['question' => $question->id]);

        // Confirm we have created 1 additional question.
        $this->assertEquals($initialcount + 1, $DB->count_records('question'));

        // Backup quiz.
        $bc = new \backup_controller(\backup::TYPE_1ACTIVITY, $quiz->cmid, \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO, \backup::MODE_IMPORT, $USER->id);
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();

        // Restore the backup into the same course.
        $rc = new \restore_controller($backupid, $course1->id, \backup::INTERACTIVE_NO, \backup::MODE_IMPORT,
            $USER->id, \backup::TARGET_CURRENT_ADDING);
        $rc->execute_precheck();
        $rc->execute_plan();
        $rc->destroy();

        // Both quizzes should refer to the same original question.
        $quizzes = get_fast_modinfo($course1->id)->get_instances_of('quiz');
        $this->assertCount(2, $quizzes);
        foreach ($quizzes as $quiz) {
            $structure = \mod_quiz\question\bank\qbank_helper::get_question_structure($quiz->instance, $quiz->context);
            $this->assertEquals($structure[1]->questionid, $question->id);
        }

        // There should be no additional questions created during the restore.
        $this->assertEquals($initialcount + 1, $DB->count_records('question'));
    }

    /**
     * Data provider for test_restore_answer_validation.
     *
     * @return array Datasets with the answer in the backup and whether it is valid.
     */
    public static function restore_answer_validation_provider(): array {
        return [
            'number' => ['answer' => '3.14', 'valid' => true],
            'number_with_spaces' => ['answer' => ' 3.14 ', 'valid' => true],
            'exponent' => ['answer' => '1e-20', 'valid' => true],
            'any_answer' => ['answer' => '*', 'valid' => true],
            'cloze_tolerance_syntax' => ['answer' => '9:0', 'valid' => false],
            'text' => ['answer' => 'abc', 'valid' => false],
        ];
    }

    /**
     * Restoring a numerical question with an answer that is not a number fails in the prechecks.
     *
     * @param string $answer The answer stored in the backup.
     * @param bool $valid Whether the answer is valid.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('restore_answer_validation_provider')]
    public function test_restore_answer_validation(string $answer, bool $valid): void {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $this->resetAfterTest();
        $this->setAdminUser();

        // Create a quiz with a numerical question in the question bank of the quiz.
        $generator = $this->getDataGenerator();
        $course1 = $generator->create_course();
        $course2 = $generator->create_course();
        $quiz = $generator->get_plugin_generator('mod_quiz')->create_instance(['course' => $course1->id]);
        /** @var \core_question_generator $questiongenerator */
        $questiongenerator = $generator->get_plugin_generator('core_question');
        $cat = $questiongenerator->create_question_category(['contextid' => \context_module::instance($quiz->cmid)->id]);
        $question = $questiongenerator->create_question('numerical', 'pi', ['category' => $cat->id]);
        quiz_add_quiz_question($question->id, $quiz);

        // Store the answer directly, like data that never went through the question form.
        $answers = $DB->get_records('question_answers', ['question' => $question->id], 'id');
        $DB->set_field('question_answers', 'answer', $answer, ['id' => reset($answers)->id]);

        // Backup the quiz and try to restore it into another course.
        $bc = new \backup_controller(
            \backup::TYPE_1ACTIVITY,
            $quiz->cmid,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id,
        );
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();
        $rc = new \restore_controller(
            $backupid,
            $course2->id,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id,
            \backup::TARGET_EXISTING_ADDING,
        );

        if (!$valid) {
            try {
                $rc->execute_precheck();
                $this->fail('The prechecks must fail for an invalid answer.');
            } catch (\moodle_exception $e) {
                $this->assertSame('restoreanswernotanumber', $e->errorcode);
                $this->assertSame(s($answer), $e->a->answer);
            } finally {
                $rc->destroy();
            }
            $this->assertFalse($DB->get_manager()->table_exists('backup_ids_temp'));
            $this->assertEmpty(get_fast_modinfo($course2->id)->get_instances_of('quiz'));
            return;
        }

        $rc->execute_precheck();
        $this->assertArrayNotHasKey('errors', $rc->get_precheck_results());
        $rc->execute_plan();
        $rc->destroy();
        $this->assertCount(1, get_fast_modinfo($course2->id)->get_instances_of('quiz'));
    }
}
