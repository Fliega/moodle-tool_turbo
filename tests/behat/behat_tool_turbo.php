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

// NOTE: no MOODLE_INTERNAL test here, this file may be required by behat before including /config.php.

require_once(__DIR__ . '/../../../../../lib/behat/behat_base.php');

/**
 * Steps of the Turbo Performance Suite.
 *
 * @package    tool_turbo
 * @category   test
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_tool_turbo extends behat_base {
    /**
     * Ends the session of a person while a page of Turbo is open.
     *
     * @When the session of :username ends beside Turbo
     * @param string $username
     */
    public function session_ends(string $username): void {
        \core\session\manager::destroy_user_sessions($this->get_user_id_by_identifier($username));
    }

    /**
     * Another administrator deletes a window while the page is open.
     *
     * @When somebody else deletes the exam window :name
     * @param string $name
     */
    public function window_is_deleted(string $name): void {
        global $DB;
        $DB->delete_records('tool_turbo_exam_windows', ['name' => $name]);
    }

    /**
     * Sends an action that the page offers no button for.
     *
     * @When /^I send the Turbo action "(?P<query>[^"]*)" without a button$/
     * @param string $query For example settopology&profile=cluster_lb.
     */
    public function send_action(string $query): void {
        $address = json_encode((new moodle_url('/admin/tool/turbo/action.php'))->out(false));
        $query = json_encode('action=' . $query);
        $this->execute_script(<<<JS
            const form = document.createElement('form');
            form.method = 'post';
            form.action = {$address};
            new URLSearchParams({$query} + '&sesskey=' + M.cfg.sesskey).forEach((value, name) => {
                const field = document.createElement('input');
                field.type = 'hidden';
                field.name = name;
                field.value = value;
                form.append(field);
            });
            document.body.append(form);
            form.submit();
            JS);
    }

    /**
     * Checks that a page of Turbo is refused. An error page would fail the step, so it is left again here.
     *
     * @Then Turbo refuses the page :page
     * @param string $page File name with parameters.
     */
    public function page_is_refused(string $page): void {
        $this->getSession()->visit($this->locate_path('/admin/tool/turbo/' . $page));
        $html = $this->getSession()->getPage()->getContent();
        $this->getSession()->visit($this->locate_path('/'));
        if (!preg_match('/Access denied|accessdenied|sectionerror|do not currently have permissions/i', $html)) {
            throw new \Behat\Mink\Exception\ExpectationException('The page was not refused.', $this->getSession());
        }
    }
}
