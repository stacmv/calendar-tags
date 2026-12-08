<?php
/**
 * Example configuration file for Calendar Tag Scheduler
 *
 * SETUP INSTRUCTIONS:
 * 1. Copy this file to config/config.php
 * 2. Customize the settings below
 * 3. config.php is in .gitignore and will not be committed
 *
 * SCHEMA
 *
 * 'slots' — the time slots of the day:
 *   'actions' — required, the action prefixes allowed in the slot
 *   'days'    — optional, when the slot exists (default: every day)
 *   'time'    — optional, when the action happens (default: the whole day)
 *
 * 'actions' — the actions and their tags:
 *   ['EDU' => ['tags' => [ ['code' => ..., 'period' => ..., 'priority' => ...], ... ]]]
 *
 * Tag properties:
 *   'code'                   — the code of the tag; the first segment is the action
 *   'period'                 — minimum days between two appearances (mutually
 *                              exclusive with 'recurrence')
 *   'recurrence'             — calendar recurrence ('3 months', '6 weeks', '2 years')
 *   'last'                   — the anchor of a recurrence; used ONLY when the
 *                              state has no last occurrence for the tag
 *   'priority'               — tiebreaker (1..5, default 3)
 *   'allowSameDayRepetition' — default false: the tag does not take two slots
 *                              on the same day
 *   'onMiss'                 — 'skip' (default) or 'shift': what to do when the
 *                              tag lost its slot to a higher priority tag
 *
 * DAYS RULES
 *   'daily' | 'weekdays' | 'weekends' | 'Mon,Wed,Fri'
 *   ['daily'   => true]
 *   ['weekday' => ['Mon','Пн',1..7]]
 *   ['monthday' => [5, 20]]                       (5 and 20 of every month)
 *   ['nth'     => ['nth' => 1, 'weekday' => ['Sat','Sun'], 'in' => 'month']]
 *   ['every'   => ['every' => 2, 'unit' => 'weeks', 'from' => ['weekday' => ['Tue']]]]
 *   ['dates'   => ['2026-12-01']]
 *   ['except'  => <rule>]
 *   ['dynamic' => fn(DateTimeInterface $d) => true|false|null|['A','V']]
 *   ['dynamic' => ['cmd' => 'php bin/slots.php --slot=Дорога {date}']]
 *
 *   A rule allows the slot, 'except' forbids it, a dynamic rule that returns
 *   false (exit code 1) forbids it and one that returns null (exit code 2)
 *   says nothing.
 */

require_once __DIR__ . '/../src/ObsidianCalendar.php';

// The calendar of the Obsidian vault — used by the dynamic slots.
$calendar = 'O:/obsidian/notes/@Calendar/calendar.md';

return [
    /**
     * Time slots.
     */
    'slots' => [
        'Утро' => [
            'actions' => ['EDU', 'R'],
            'days'    => 'daily',
            'time'    => '08:00-09:30',
        ],
        'Завтрак' => [
            'actions' => ['V', 'A'],
            'days'    => 'daily',
            'time'    => '09:30-10:00',
        ],
        'Дорога' => [
            'actions' => ['V', 'A'],
            // The slot exists on the days the calendar mentions a trip.
            'days'    => [['dynamic' => ObsidianCalendar::matcher($calendar, ['Дорога в офис', 'Дорога домой', 'Дорога к'])]],
            'time'    => ['10:00-12:00', '20:00-21:00'],
        ],
        'Вечер' => [
            'actions' => ['V', 'R', 'A'],
            'days'    => 'daily',
            'time'    => '21:00-23:00',
        ],
        'Спорт' => [
            'actions' => ['SPORT'],
            'days'    => 'daily',
        ],
    ],

    /**
     * Actions and their tags.
     */
    'actions' => [
        ['EDU' => ['tags' => [
            ['code' => 'EDU-BOOK-AI', 'period' => 6, 'priority' => 5],
            ['code' => 'EDU-BOOK-cn', 'period' => 4, 'priority' => 3],
        ]]],
        ['A' => ['tags' => [
            ['code' => 'A-PODCASTS', 'period' => 2, 'priority' => 4],
        ]]],
        ['V' => ['tags' => [
            ['code' => 'V-Movie-KP', 'period' => 5, 'priority' => 5],
        ]]],
        // A rare event: it happens every three months, the anchor is the last
        // time it happened (the state remembers it, 'last' is only a fallback).
        ['EVT' => ['tags' => [
            ['code' => 'EVT-TRIP', 'recurrence' => '3 months', 'last' => '2026-08-14',
             'priority' => 5, 'onMiss' => 'shift'],
        ]]],
        // A fixed appointment: every Monday, Wednesday and Friday. The tag is
        // expected on those days — when it does not fit into a slot, the
        // 'onMiss' policy decides (for a required tag the default is 'shift').
        ['SPORT' => ['tags' => [
            ['code' => 'SPORT-тренер', 'times' => '3/week',
             'days' => [['weekday' => ['Пн', 'Ср', 'Пт']]], 'required' => true,
             'priority' => 5],
            // Two or three times a week, on any day but the training days.
            ['code' => 'SPORT-бег', 'times' => '2-3/week',
             'days' => [['except' => ['weekday' => ['Пн', 'Ср', 'Пт']]]],
             'priority' => 3],
        ]]],
    ],

    /**
     * Compatibility rules between the tags.
     *
     *   ['mutex'    => [...]] — not more than one tag of the group per day; the
     *                          conflict is resolved by the priority.
     *   ['together' => [...]] — the two tags belong to the same day.
     */
    'rules' => [
        ['mutex' => ['SPORT-тренер', 'SPORT-бег']],
    ],

    /**
     * Paths of the external data.
     */
    'paths' => [
        'calendar' => $calendar,
    ],

    /**
     * Where the state files live.
     */
    'state' => [
        'schedule' => 'state/schedule.json',
        'history'  => 'state/history.json',
    ],

    /**
     * How the history is used:
     *   lookbackDays — the window of the previous period that is taken into account
     *   keepDays     — how long the planned days are kept
     *   strategies   — balancePeriods | boostPriority | none
     */
    'history' => [
        'lookbackDays' => 30,
        'keepDays'     => 180,
        'strategies'   => ['balancePeriods'],
    ],

    'timezone' => 'Europe/Moscow',

    /**
     * The reference date for the anchors of the rules; null means today.
     */
    'anchor' => null,
];
