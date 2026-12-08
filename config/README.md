# Configuration Directory

This directory contains configuration files for the Calendar Tag Scheduler.

## Setup

1. **Copy the example config:**
   ```bash
   cp config/config.example.php config/config.php
   ```
   (or `make install`)

2. **Edit `config/config.php`** — the slots, the actions with their tags, the paths and the history
   settings.

3. **Run the scheduler:**
   ```bash
   make up      # generate 30 days from today, confirm, write the state
   ```

## Files

- **`config.example.php`** - Template file (committed to git)
- **`config.php`** - Your personal config (ignored by git)
- **`README.md`** - This file

## Configuration Options

### Slots

A slot says **what** may happen in it, **when** it exists and **when** the action happens:

```php
'Утро' => [
    'actions' => ['EDU', 'R'],        // required: the actions allowed in the slot
    'days'    => 'daily',             // optional: when the slot exists (default: every day)
    'time'    => '08:00-09:30',       // optional: when it happens (default: the whole day)
],
```

`time` accepts a list of ranges: `'10:00-12:00, 20:00-21:00'`. It is a display detail (the dashboard
widget); the ICS export is always all-day.

### When a slot exists (`days`)

| Rule | Example |
|---|---|
| every day | `'daily'` |
| days of week | `['weekday' => ['Mon','Пн','Ср']]` |
| days of month | `['monthday' => [5, 20]]` |
| nth weekday of a month | `['nth' => ['nth' => 1, 'weekday' => ['Sat','Sun'], 'in' => 'month']]` |
| every N days/weeks/months | `['every' => ['every' => 2, 'unit' => 'weeks', 'from' => ['weekday' => ['Tue']]]]` |
| specific dates | `['dates' => ['2026-12-01']]` |
| exception | `['except' => ['weekday' => ['Sat','Sun']]]` |
| dynamic | `['dynamic' => fn(DateTimeInterface $d) => true]` |
| external script | `['dynamic' => ['cmd' => 'php bin/slots.php --slot=Дорога {date}']]` |

Several rules can be combined; the positive rules are unioned, `except` subtracts. A dynamic rule may
return `true` (the slot exists), `false` (forbidden) or `null` (no opinion); a script answers with the
exit code 0/1/2.

### Actions and tags

```php
'actions' => [
    ['EDU' => ['tags' => [
        ['code' => 'EDU-BOOK-AI', 'period' => 6, 'priority' => 5],
        ['code' => 'EVT-TRIP', 'recurrence' => '3 months', 'last' => '2026-08-14', 'onMiss' => 'shift'],
        ['code' => 'SPORT-тренер', 'times' => '3/week',
         'days' => [['weekday' => ['Пн', 'Ср', 'Пт']]], 'required' => true],
    ]]],
],
```

The list of the tags may also be a **callable** — it is called when the config is loaded and must
return the list of the tag definitions:

```php
['PR' => ['tags' => function (Config $config) {
    return WeeklyProjects::tagsForWeek(
        $config->paths['week_plan'] ?? '',
        ['Работа', 'Дело и Развитие'],
        5
    );
}]],
```

`WeeklyProjects` reads the plan of the current week (`@Weekly/<ISO week>.md`, the counters in the name
are tolerated), counts the tasks of the given sections and turns the busiest projects into tags
(`PR-<project>`); the period and the priority come from the profile by the rank.

| Property | Meaning |
|---|---|
| `code` | the code of the tag; the first segment is the action |
| `period` | minimum days between two appearances |
| `times` | the frequency per unit: `'2-3/week'`, `'3/week'`, `'1 per month'` |
| `recurrence` | calendar recurrence (`'3 months'`, `'6 weeks'`, `'2 years'`) |
| `days` | the days the tag is allowed on (the same rules as the slots) |
| `required` | the tag is expected on every day its `days` allow |
| `last` | the anchor of a recurrence; used only when the state has no last occurrence |
| `priority` | tiebreaker (1..5, default 3) |
| `allowSameDayRepetition` | default false: the tag does not take two slots on the same day |
| `onMiss` | `skip` (default) or `shift`: what to do when the tag lost its slot |

Exactly one of `period`, `times` and `recurrence` — the frequency of the tag. `times` is the friendly
form: `'3/week'` becomes the minimum interval of 2 days (so that a tag with its own days can appear on
every one of them), and the balance strategy pulls the real frequency to the middle of the range.

A tag with `required` is expected on its days: it competes with the other tags by priority, and when it
loses, the `onMiss` policy decides (for a required tag the default is `shift`).

### Compatibility rules

```php
'rules' => [
    ['mutex'    => ['SPORT-тренер', 'SPORT-бег']],   // not more than one of the group per day
    ['together' => ['VIP-поздравление', 'MENU-торт']], // they belong to the same day
],
```

A `mutex` conflict is resolved by the priority: the tag with the higher priority stays (a required tag
wins first), the others drop out of that day and do not count as used. A `together` pair where only one
of them made it into the day is reported.

Capacity rule: for each slot, sum(1/period) across all eligible tags should stay ≤ 1.0
Run the scheduler and check "АНАЛИЗ ЁМКОСТИ СЛОТОВ" to detect overloaded slots.

### Paths, state and history

```php
'paths'   => ['calendar' => 'O:/obsidian/notes/@Calendar/calendar.md'],
'state'   => ['schedule' => 'state/schedule.json', 'history' => 'state/history.json'],
'history' => ['lookbackDays' => 30, 'keepDays' => 180, 'strategies' => ['balancePeriods']],
'timezone'=> 'Europe/Moscow',
'anchor'  => null,   // the reference date of the rule anchors; null means today
```

## Security Note

**Never commit `config.php` to version control!** It's already in `.gitignore` to keep your personal content preferences private.
