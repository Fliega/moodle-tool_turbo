<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace tool_turbo\form;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Exam Shield window form.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class exam_window extends \moodleform {
    /**
     * Definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $mform->addElement('text', 'name', get_string('windowname', 'tool_turbo'), ['size' => 40]);
        $mform->setType('name', PARAM_RAW_TRIMMED);
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');

        $mform->addElement('course', 'courseids', get_string('windowcourses', 'tool_turbo'), ['multiple' => true]);
        $mform->addHelpButton('courseids', 'windowcourses', 'tool_turbo');

        $mform->addElement('date_time_selector', 'timestart', get_string('windowfrom', 'tool_turbo'));
        $mform->setDefault('timestart', time() + HOURSECS);
        // Values in minutes; format_time() gives correct singular and plural labels ("1 hour", "1 hour 30 mins").
        $durations = [];
        foreach ([60, 90, 120, 150, 180, 240, 300, 360, 480] as $minutes) {
            $durations[$minutes] = format_time($minutes * MINSECS);
        }
        $mform->addElement('select', 'duration', get_string('windowduration', 'tool_turbo'), $durations);
        $mform->setDefault('duration', 120);
        $mform->addHelpButton('duration', 'windowduration', 'tool_turbo');
        $this->add_action_buttons(false, get_string('schedulewindow', 'tool_turbo'));
    }

    /**
     * Validation.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if ((int)$data['timestart'] + (int)$data['duration'] * MINSECS <= time()) {
            $errors['timestart'] = get_string('errorwindowpast', 'tool_turbo');
        }
        if (strlen(implode(',', (array)($data['courseids'] ?? []))) > \tool_turbo\local\engine\exam_shield::COURSEIDS_LENGTH) {
            $errors['courseids'] = get_string('errorwindowcourses', 'tool_turbo');
        }
        return $errors;
    }
}
