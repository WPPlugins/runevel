(function () {
    'use strict';

    var days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    function wallClock(format, now) {
        var parts = {};
        format.formatToParts(now).forEach(function (part) {
            parts[part.type] = part.value;
        });
        var day = new Date(Date.UTC(Number(parts.year), Number(parts.month) - 1, Number(parts.day)));
        var previous = new Date(day.getTime() - 86400000);
        return {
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

    var indicators = [];
    document.querySelectorAll('[data-runevel-hours-status]').forEach(function (node) {
        try {
            var schedule = JSON.parse(node.getAttribute('data-runevel-hours-status'));
            var format = new Intl.DateTimeFormat('en-US', {
                timeZone: schedule.zone, calendar: 'gregory', numberingSystem: 'latn',
                year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23'
            });
            if (typeof format.formatToParts === 'function') {
                indicators.push({ node: node, schedule: schedule, format: format });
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
            var state = statusAt(item.schedule, wallClock(item.format, now));
            var label = state ? item.schedule.labels[state] : '';
            if (item.node.textContent !== label) { item.node.textContent = label; }
            item.node.hidden = !state;
        });
        timer = setTimeout(refresh, 60000 - now.getTime() % 60000 + 30);
    }
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) { refresh(); }
    });
    refresh();
}());
