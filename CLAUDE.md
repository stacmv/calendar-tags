# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

Calendar Tag Scheduler is a PHP-based information consumption management system that distributes content sources (YouTube playlists, podcasts, books, RSS feeds, Telegram channels, etc.) across daily time slots using a priority-based hybrid scheduling algorithm. It generates a visual schedule (ASCII table), a native schedule file (JSON) and, on demand, an importable calendar file (ICS format, all-day events).

## File Structure

```
calendar-tags/
├── Makefile                 # make help / up / generate / show / ics / history / slots / lint
├── scheduler.php            # CLI entry point (up, generate, show, ics, history, slots)
├── src/                     # the classes
│   ├── Config.php           # loading, normalization and validation of the config
│   ├── SlotSpec.php         # slot: actions, days, time
│   ├── TagSpec.php          # tag: period | times | recurrence, days, required, onMiss
│   ├── DayRules.php         # the rule engine of the days (daily/weekday/monthday/nth/every/dates/except/dynamic)
│   ├── SlotTime.php         # time windows of a slot ('10:00-12:00, 20:00-21:00' or the whole day)
│   ├── CompatibilityRules.php # mutex / together between the tags
│   ├── WeeklyProjects.php    # the projects of the week plan → the dynamic tags
│   ├── Recurrence.php       # calendar recurrence ('3 months', '6 weeks', '2 years')
│   ├── Scheduler.php        # the scheduling algorithm
│   ├── PeriodMath.php       # the length of a period — the single place to change the shift math
│   ├── ShiftPlanner.php     # the shift window of a tag that lost its slot
│   ├── History.php          # the state file (planned/done/tags/anchors/ruleAnchors)
│   ├── HistoryContext.php   # the window of the previous period
│   ├── HistoryStrategy.php  # the strategy interface
│   ├── BalancePeriodsStrategy.php / BoostPriorityStrategy.php / NoStrategy.php
│   ├── StrategyPipeline.php # applies the strategies to the tags
│   ├── ScheduleFile.php     # the native schedule format (JSON)
│   ├── IcsWriter.php        # the all-day ICS export
│   ├── ObsidianCalendar.php # scanner of the calendar.md of the Obsidian vault
│   ├── Output.php           # tables, statistics, capacity analysis
│   └── AnchorStore.php      # persistence of the resolved rule anchors
├── bin/slots.php            # probe of the slot presence (for the 'dynamic' rules)
├── config/
│   ├── config.php           # personal configuration (gitignored)
│   ├── config.example.php   # configuration template
│   └── README.md            # configuration documentation
├── state/                   # generated: schedule.json + history.json (gitignored)
├── docs/DESIGN.md           # architecture and implementation details
└── CLAUDE.md
```

## Configuration

The configuration is a PHP file that returns an array:

```php
'slots' => [
    'Утро' => ['actions' => ['EDU','R'], 'days' => 'daily', 'time' => '08:00-09:30'],
],
'actions' => [
    ['EDU' => ['tags' => [
        ['code' => 'EDU-BOOK-AI', 'period' => 6, 'priority' => 5],
        ['code' => 'EVT-TRIP', 'recurrence' => '3 months', 'last' => '2026-08-14', 'onMiss' => 'shift'],
        ['code' => 'SPORT-тренер', 'times' => '3/week',
         'days' => [['weekday' => ['Пн','Ср','Пт']]], 'required' => true],
    ]]],
    // the tags may also be a callable — they are computed when the config is loaded
    ['PR' => ['tags' => fn(Config $config) => WeeklyProjects::tagsForWeek(
        $config->paths['week_plan'], ['Работа', 'Дело и Развитие'], 5
    )]],
],
'rules' => [
    ['mutex' => ['SPORT-тренер', 'SPORT-бег']],
],
```

- A tag is defined **exactly one** way: `period` (minimum days between appearances), `times`
  (`'2-3/week'`) or `recurrence` (`'3 months'`).
- `days` says when the tag is allowed on (the same rules as the slots); `required` — the tag is
  expected on every day its rules allow.
- `days` of a slot says when the slot exists; `time` is a display detail (the dashboard widget), it
  does not affect the ICS (all events are all-day).
- `rules` holds the compatibility rules: `mutex` (not more than one of the group per day, the
  conflict is resolved by the priority) and `together` (the tags belong to the same day).
- The name of a tag is not stored — the code is the identity.

## Running the Code

```bash
make help                  # the list of the targets
make up                    # generate 30 days from today, confirm, write the state
make generate              # the same without the confirmation
make show                  # print the stored schedule
make ics FROM=2026-12-03 TO=2026-12-14   # export the all-day ICS of a range
make history               # the state summary
make slots                 # which slots exist on which day (rule debugging)
make lint                  # php -l of every source file
```

Direct calls: `php scheduler.php up|generate|show|ics|history|slots [--config=FILE]`.

**Modify the schedule**: edit `config/config.php` — the slots, the actions with their tags, the paths and the
history settings. Run `make up` to regenerate: the new period takes the previous 30 days into account
(the state file), so the tags do not repeat the pattern of the last period.

## Design

Архитектура (правила дней, алгоритм размещения, история, форматы файлов), важные детали реализации,
известные ограничения и точки расширения — в **[docs/DESIGN.md](docs/DESIGN.md)**.
