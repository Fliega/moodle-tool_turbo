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

/**
 * Admin pages and settings, under Site administration > Server > Turbo Performance Suite.
 *
 * Engines that change the site (cache routing, image optimisation, table rebuilds, lazy
 * loading) are off after installation. The Command Center lists them as next steps, so an
 * admin switches them on knowingly, one at a time.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use tool_turbo\local\profiler\topology_detector;

if ($hassiteconfig || has_any_capability(['tool/turbo:view', 'tool/turbo:examshield'], context_system::instance())) {
    $ADMIN->add('server', new admin_category('tool_turbo', get_string('pluginname', 'tool_turbo')));
    $ADMIN->add('tool_turbo', new admin_externalpage(
        'tool_turbo_dashboard',
        get_string('commandcenter', 'tool_turbo'),
        new moodle_url('/admin/tool/turbo/index.php'),
        'tool/turbo:view'
    ));
    $ADMIN->add('tool_turbo', new admin_externalpage(
        'tool_turbo_report',
        get_string('reports', 'tool_turbo'),
        new moodle_url('/admin/tool/turbo/report.php'),
        'tool/turbo:view'
    ));
    $ADMIN->add('tool_turbo', new admin_externalpage(
        'tool_turbo_examshield',
        get_string('examshield', 'tool_turbo'),
        new moodle_url('/admin/tool/turbo/examshield.php'),
        'tool/turbo:examshield'
    ));
}

if ($hassiteconfig) {
    $pages = [
        'general' => new admin_settingpage('tool_turbo_general', get_string('settings_general', 'tool_turbo')),
        'frontend' => new admin_settingpage('tool_turbo_frontend', get_string('settings_frontend', 'tool_turbo')),
        'media' => new admin_settingpage('tool_turbo_media', get_string('settings_media', 'tool_turbo')),
        'redis' => new admin_settingpage('tool_turbo_redis', get_string('settings_redis', 'tool_turbo')),
        'maintenance' => new admin_settingpage('tool_turbo_maintenance', get_string('settings_maintenance', 'tool_turbo')),
    ];

    if ($ADMIN->fulltree) {
        $back = static fn(string $id): admin_setting_heading => new admin_setting_heading(
            'tool_turbo/backlink_' . $id,
            '',
            html_writer::link(
                new moodle_url('/admin/tool/turbo/index.php'),
                get_string('backtocommandcenter', 'tool_turbo'),
                ['class' => 'btn btn-outline-secondary btn-sm']
            )
        );
        $purge = static function (): void {
            cache::make('tool_turbo', 'status')->purge();
        };

        // General.
        $page = $pages['general'];
        $page->add($back('general'));
        $page->add(new admin_setting_configcheckbox(
            'tool_turbo/enabled',
            get_string('enabled', 'tool_turbo'),
            get_string('enabled_desc', 'tool_turbo'),
            1
        ));
        $profiles = ['' => get_string('topology_auto', 'tool_turbo')];
        foreach (topology_detector::PROFILES as $profile) {
            $profiles[$profile] = get_string('topology_' . $profile, 'tool_turbo');
        }
        $setting = new admin_setting_configselect(
            'tool_turbo/topology',
            get_string('topology', 'tool_turbo'),
            get_string(
                'topology_desc',
                'tool_turbo',
                (new moodle_url('/admin/tool/turbo/index.php', ['view' => 'topology']))->out()
            ),
            '',
            $profiles
        );
        $setting->set_updatedcallback($purge);
        $page->add($setting);
        $page->add(new admin_setting_configcheckbox(
            'tool_turbo/autowarm',
            get_string('autowarm', 'tool_turbo'),
            get_string('autowarm_desc', 'tool_turbo'),
            1
        ));
        $page->add(new admin_setting_configcheckbox(
            'tool_turbo/mucauto',
            get_string('mucauto', 'tool_turbo'),
            get_string('mucauto_desc', 'tool_turbo'),
            0
        ));
        $page->add(new admin_setting_heading(
            'tool_turbo/governor',
            get_string('governor', 'tool_turbo'),
            get_string('governor_desc', 'tool_turbo')
        ));
        $page->add(new admin_setting_configselect(
            'tool_turbo/maxloadpercore',
            get_string('maxloadpercore', 'tool_turbo'),
            get_string('maxloadpercore_desc', 'tool_turbo'),
            '0.8',
            ['0.5' => '0.5', '0.6' => '0.6', '0.7' => '0.7', '0.8' => '0.8', '1.0' => '1.0', '1.5' => '1.5']
        ));
        $page->add(new admin_setting_configselect(
            'tool_turbo/windowmode',
            get_string('windowmode', 'tool_turbo'),
            get_string('windowmode_desc', 'tool_turbo'),
            'learned',
            [
                'learned' => get_string('windowmode_learned', 'tool_turbo'),
                'fixed' => get_string('windowmode_fixed', 'tool_turbo'),
            ]
        ));
        $hours = array_combine(range(0, 23), array_map(static fn($h) => sprintf('%02d:00', $h), range(0, 23)));
        $page->add(new admin_setting_configselect(
            'tool_turbo/windowstart',
            get_string('windowstart', 'tool_turbo'),
            '',
            1,
            $hours
        ));
        $page->add(new admin_setting_configselect('tool_turbo/windowend', get_string('windowend', 'tool_turbo'), '', 5, $hours));
        $page->hide_if('tool_turbo/windowstart', 'tool_turbo/windowmode', 'eq', 'learned');
        $page->hide_if('tool_turbo/windowend', 'tool_turbo/windowmode', 'eq', 'learned');

        // Front end and profiler.
        $page = $pages['frontend'];
        $page->add($back('frontend'));
        $page->add(new admin_setting_configcheckbox(
            'tool_turbo/lazyload',
            get_string('lazyload', 'tool_turbo'),
            get_string('lazyload_desc', 'tool_turbo'),
            0
        ));
        $page->add(new admin_setting_configselect(
            'tool_turbo/eagerimages',
            get_string('eagerimages', 'tool_turbo'),
            get_string('eagerimages_desc', 'tool_turbo'),
            2,
            array_combine(range(0, 6), range(0, 6))
        ));
        $page->hide_if('tool_turbo/eagerimages', 'tool_turbo/lazyload');
        $page->add(new admin_setting_configtextarea(
            'tool_turbo/preconnect',
            get_string('preconnect', 'tool_turbo'),
            get_string('preconnect_desc', 'tool_turbo'),
            '',
            PARAM_TEXT
        ));
        $page->add(new admin_setting_heading(
            'tool_turbo/profilerheading',
            get_string('profiler', 'tool_turbo'),
            get_string('profiler_desc', 'tool_turbo')
        ));
        $page->add(new admin_setting_configcheckbox('tool_turbo/profiler', get_string('profilerenable', 'tool_turbo'), '', 1));
        $page->add(new admin_setting_configselect(
            'tool_turbo/samplerate',
            get_string('samplerate', 'tool_turbo'),
            get_string('samplerate_desc', 'tool_turbo'),
            '1',
            ['0.1' => '0.1 %', '0.5' => '0.5 %', '1' => '1 %', '2' => '2 %', '5' => '5 %', '10' => '10 %']
        ));
        $page->hide_if('tool_turbo/samplerate', 'tool_turbo/profiler');
        $page->add(new admin_setting_configselect(
            'tool_turbo/telemetrydays',
            get_string('telemetrydays', 'tool_turbo'),
            '',
            30,
            [7 => get_string('numdays', '', 7), 14 => get_string('numdays', '', 14), 30 => get_string('numdays', '', 30),
            90 => get_string(
                'numdays',
                '',
                90
            )]
        ));

        // Media.
        $page = $pages['media'];
        $page->add($back('media'));
        $page->add(new admin_setting_configcheckbox(
            'tool_turbo/media',
            get_string('mediaenable', 'tool_turbo'),
            get_string('mediaenable_desc', 'tool_turbo'),
            0
        ));
        $page->add(new admin_setting_configcheckbox(
            'tool_turbo/mediaquietonly',
            get_string('mediaquietonly', 'tool_turbo'),
            get_string('mediaquietonly_desc', 'tool_turbo'),
            1
        ));
        $page->add(new admin_setting_configselect(
            'tool_turbo/mediamaxwidth',
            get_string('mediamaxwidth', 'tool_turbo'),
            get_string('mediamaxwidth_desc', 'tool_turbo'),
            1920,
            [1280 => '1280 px', 1600 => '1600 px', 1920 => '1920 px', 2560 => '2560 px']
        ));
        $page->add(new admin_setting_configselect(
            'tool_turbo/mediaquality',
            get_string('mediaquality', 'tool_turbo'),
            get_string('mediaquality_desc', 'tool_turbo'),
            82,
            [70 => '70', 75 => '75', 80 => '80', 82 => '82', 85 => '85', 90 => '90']
        ));
        $page->add(new admin_setting_configselect(
            'tool_turbo/mediaminkb',
            get_string('mediaminkb', 'tool_turbo'),
            get_string('mediaminkb_desc', 'tool_turbo'),
            200,
            [100 => '100 KB', 200 => '200 KB', 500 => '500 KB', 1024 => '1 MB']
        ));
        $page->add(new admin_setting_configselect(
            'tool_turbo/mediaminsaving',
            get_string('mediaminsaving', 'tool_turbo'),
            get_string('mediaminsaving_desc', 'tool_turbo'),
            10,
            [5 => '5 %', 10 => '10 %', 20 => '20 %', 30 => '30 %']
        ));
        $page->add(new admin_setting_configtextarea(
            'tool_turbo/mediaareas',
            get_string('mediaareas', 'tool_turbo'),
            get_string('mediaareas_desc', 'tool_turbo'),
            \tool_turbo\local\engine\media_optimizer::DEFAULT_AREAS,
            PARAM_TEXT
        ));

        // Redis.
        $page = $pages['redis'];
        $page->add($back('redis'));
        $page->add(new admin_setting_configcheckbox(
            'tool_turbo/redisguard',
            get_string('redisguard', 'tool_turbo'),
            get_string('redisguard_desc', 'tool_turbo'),
            1
        ));
        $page->add(new admin_setting_configselect(
            'tool_turbo/redisthreshold',
            get_string('redisthreshold', 'tool_turbo'),
            get_string('redisthreshold_desc', 'tool_turbo'),
            85,
            [70 => '70 %', 75 => '75 %', 80 => '80 %', 85 => '85 %',
            90 => '90 %']
        ));
        $page->add(new admin_setting_configtextarea(
            'tool_turbo/redisdemotable',
            get_string('redisdemotable', 'tool_turbo'),
            get_string('redisdemotable_desc', 'tool_turbo'),
            implode("\n", \tool_turbo\local\engine\redis_guardian::DEFAULT_DEMOTABLE),
            PARAM_TEXT
        ));
        $page->add(new admin_setting_configcheckbox(
            'tool_turbo/redisautorestore',
            get_string('redisautorestore', 'tool_turbo'),
            get_string('redisautorestore_desc', 'tool_turbo'),
            0
        ));

        // Maintenance and Exam Shield.
        $page = $pages['maintenance'];
        $page->add($back('maintenance'));
        $page->add(new admin_setting_configcheckbox(
            'tool_turbo/dbanalyze',
            get_string('dbanalyze', 'tool_turbo'),
            get_string('dbanalyze_desc', 'tool_turbo'),
            1
        ));
        $page->add(new admin_setting_configcheckbox(
            'tool_turbo/dboptimize',
            get_string('dboptimize', 'tool_turbo'),
            get_string('dboptimize_desc', 'tool_turbo'),
            0
        ));
        $page->add(new admin_setting_configselect(
            'tool_turbo/dbmaxtablemb',
            get_string('dbmaxtablemb', 'tool_turbo'),
            get_string('dbmaxtablemb_desc', 'tool_turbo'),
            2048,
            [512 => '512 MB', 1024 => '1 GB', 2048 => '2 GB',
            5120 => '5 GB',
            10240 => '10 GB']
        ));
        $page->add(new admin_setting_configselect(
            'tool_turbo/logretention',
            get_string('logretention', 'tool_turbo'),
            get_string('logretention_desc', 'tool_turbo'),
            0,
            [0 => get_string('logretention_off', 'tool_turbo'),
                180 => get_string('numdays', '', 180), 365 => get_string('numdays', '', 365),
            730 => get_string(
                'numdays',
                '',
                730
            ),
            1095 => get_string(
                'numdays',
                '',
                1095
            )]
        ));
        $page->add(new admin_setting_heading(
            'tool_turbo/examheading',
            get_string('examshield', 'tool_turbo'),
            get_string('examshield_settings_desc', 'tool_turbo')
        ));
        $page->add(new admin_setting_configtextarea(
            'tool_turbo/examtasks',
            get_string('examtasks', 'tool_turbo'),
            get_string('examtasks_desc', 'tool_turbo'),
            implode("\n", \tool_turbo\local\engine\exam_shield::DEFAULT_TASKS),
            PARAM_TEXT
        ));
    }

    foreach ($pages as $page) {
        $ADMIN->add('tool_turbo', $page);
    }
}
