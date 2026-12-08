(function () {
    'use strict';

    var days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    var minuteMs = 60000;
    var dayMs = 86400000;

    function wallClock(format, now) {
        var parts = {};
        format.formatToParts(now).forEach(function (part) {
            parts[part.type] = part.value;
        });
        var day = new Date(Date.UTC(Number(parts.year), Number(parts.month) - 1, Number(parts.day)));
        var previous = new Date(day.getTime() - dayMs);
        return {
            midnight: day.getTime(),
            date: day.toISOString().slice(0, 10),
            day: days[day.getUTCDay()],
            previousDate: previous.toISOString().slice(0, 10),
            previousDay: days[previous.getUTCDay()],
            minute: Number(parts.hour) * 60 + Number(parts.minute)
        };
    }

    function specialOn(schedule, date) {
        return schedule.dates.find(function (period) {
            return period.from <= date && date <= period.through;
        });
    }

    function rowsFor(schedule, day, special) {
        if (!special) {
            return schedule.weekly.filter(function (row) { return row.day === day; });
        }
        var rows = [special];
        if (special.second_opens) {
            rows.push({ state: 'open', opens: special.second_opens, closes: special.second_closes });
        }
        return rows;
    }

    function clockMinute(value) {
        var time = value.split(':');
        return Number(time[0]) * 60 + Number(time[1]);
    }

    function openOnDay(row, now) {
        if (row.state === 'all_day') { return true; }
        if (row.state !== 'open') { return false; }
        var start = clockMinute(row.opens);
        var end = clockMinute(row.closes);
        return now >= start && (end < start || now < end);
    }

    function overnight(row, now) {
        if (row.state !== 'open') { return false; }
        var start = clockMinute(row.opens);
        var end = clockMinute(row.closes);
        return end < start && now < end;
    }

    function statusAt(schedule, clock) {
        var specialToday = specialOn(schedule, clock.date);
        var rows = rowsFor(schedule, clock.day, specialToday);
        if (rows.some(function (row) { return openOnDay(row, clock.minute); })) { return 'open'; }
        // A special schedule governs the entire local date, including its early hours.
        if (!specialToday && rowsFor(schedule, clock.previousDay, specialOn(schedule, clock.previousDate)).some(function (row) {
            return overnight(row, clock.minute);
        })) { return 'open'; }
        return rows.length ? 'closed' : '';
    }

    function wallMinute(format, instant) {
        var clock = wallClock(format, new Date(instant));
        return clock.midnight + clock.minute * minuteMs;
    }

    function openingCandidates(format, day, rows) {
        // This UTC window includes the entire date in every supported time zone.
        var left = day - 16 * 60 * minuteMs;
        var right = day + 40 * 60 * minuteMs;
        var earlierOffset = wallMinute(format, left) - left;
        var laterOffset = wallMinute(format, right) - right;
        var offsets = [earlierOffset];
        var candidates = [];
        if (earlierOffset !== laterOffset) {
            offsets.push(laterOffset);
            // The clock change can start an open interval whose usual start time was skipped.
            while (right - left > minuteMs) {
                var middle = left + Math.floor((right - left) / (2 * minuteMs)) * minuteMs;
                if (wallMinute(format, middle) - middle === earlierOffset) {
                    left = middle;
                } else {
                    right = middle;
                }
            }
            if (wallClock(format, new Date(right)).midnight === day) {
                candidates.push(right);
            }
        }
        rows.forEach(function (row) {
            if (row.state === 'closed') { return; }
            var localStart = day + (row.state === 'all_day' ? 0 : clockMinute(row.opens)) * minuteMs;
            offsets.forEach(function (offset) {
                var instant = localStart - offset;
                if (wallMinute(format, instant) === localStart) { candidates.push(instant); }
            });
        });
        return candidates.sort(function (a, b) { return a - b; });
    }

    function nextOpening(item, clock, now) {
        var day = clock.midnight;
        // After the configured exceptions, the regular schedule repeats within a week.
        for (var i = 0; i < item.schedule.dates.length + 8; i++) {
            var date = new Date(day);
            if (date.getUTCFullYear() > 9999) { return null; }
            var special = specialOn(item.schedule, date.toISOString().slice(0, 10));
            var rows = rowsFor(item.schedule, days[date.getUTCDay()], special);
            if (!rows.length) { return null; }
            if (special && special.state === 'closed') {
                day = Date.parse(special.through + 'T00:00:00Z') + dayMs;
                continue;
            }
            var candidate = openingCandidates(item.format, day, rows).find(function (instant) {
                return instant > now
                    && statusAt(item.schedule, wallClock(item.format, new Date(instant))) === 'open'
                    && statusAt(item.schedule, wallClock(item.format, new Date(instant - minuteMs))) !== 'open';
            });
            if (typeof candidate === 'number') { return new Date(candidate); }
            day += dayMs;
        }
        return null;
    }

    var indicators = [];
    document.querySelectorAll('[data-runevel-hours-status]').forEach(function (node) {
        try {
            var schedule = JSON.parse(node.getAttribute('data-runevel-hours-status'));
            var format = new Intl.DateTimeFormat('en-US', {
                timeZone: schedule.zone, calendar: 'gregory', numberingSystem: 'latn',
                year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23'
            });
            if (typeof format.formatToParts === 'function') {
                var openingFormat = schedule.next_opening ? new Intl.DateTimeFormat(schedule.next_opening.locale, {
                    timeZone: schedule.zone, weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit'
                }) : null;
                indicators.push({ node: node, schedule: schedule, format: format, openingFormat: openingFormat });
            }
        } catch (error) {
            // Unsupported time zones leave the confirmed schedule visible.
        }
    });
    if (!indicators.length) { return; }

    var timer;
    function refresh() {
        clearTimeout(timer);
        var now = new Date();
        indicators.forEach(function (item) {
            var clock = wallClock(item.format, now);
            var state = statusAt(item.schedule, clock);
            var label = state ? item.schedule.labels[state] : '';
            if (state === 'closed' && item.openingFormat) {
                var opening = nextOpening(item, clock, now.getTime());
                if (opening) { label += ' · ' + item.schedule.next_opening.label + ' ' + item.openingFormat.format(opening); }
            }
            if (item.node.textContent !== label) { item.node.textContent = label; }
            item.node.hidden = !state;
        });
        timer = setTimeout(refresh, minuteMs - now.getTime() % minuteMs + 30);
    }
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) { refresh(); }
    });
    refresh();
}());
