<?php
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

/*
 * How long students take: the time of each exam, and of each question in it.
 *
 * site_attempts.started and .submitted say when an exam began and when it was sent (its time).
 * site_attempts.q_times (schema 21, JSON) keeps the time of each question:
 *   {"m": "server" or "browser"                      how the seconds were counted (see below)
 *    "q": {"<question id>": {"s": seconds spent on it,
 *                            "v": times it was shown (one question at a time),
 *                            "a": when it was first answered, in seconds from the start of the exam,
 *                            "c": when its answer last changed (or was cleared), in seconds from the start,
 *                            "n": answers given to it (the first one and every change)}},
 *    "on": ["<question id>", unix time]              one question at a time: the question on the screen, and since when
 *    "p":  "<question id>"                           one question at a time: the student is out of full screen on it
 *    "bt": unix time}                                all questions on one page: the browser's seconds are taken up to here
 *
 * One question at a time ("server"): the server itself notes when each question is shown and when the student
 * moves on (Save & next, Skip, Previous, Submit, the time running out), so a student cannot change the times.
 * Time out of full screen does not count (the question is hidden then).
 * All questions on one page ("browser"): the exam page counts the seconds spent on each question (the one the
 * student is answering, or else the one in view; only while the exam is on the screen) and sends them with the
 * answers. The server never takes more seconds than have passed, so they cannot be made longer than the exam.
 * When each answer was given ("a", "c") is noted by the server in both cases.
 * Exams taken before this was added have no times per question: only the time of the whole exam.
 * admin-timing.php shows all of it to the admin (Online Exam → Exam timing).
 */

const TIMING_MAX_JSON = 20000;    // bytes of browser seconds taken in one request
const TIMING_MAX_STEP = 86400;    // the most seconds one question can get at once

/* New times for a new attempt. */
function timing_blank($oneByOne, $now) {
    $t = ['m' => $oneByOne ? 'server' : 'browser', 'q' => []];
    if (!$oneByOne) {
        $t['bt'] = (int) $now;
    }
    return $t;
}

/* The attempt's times in one shape ('m' is '' when they were not recorded: an exam taken before this was added). */
function timing_of($attempt) {
    $raw = $attempt['q_times'] ?? null;
    $raw = is_array($raw) ? $raw : [];
    $t = ['m' => in_array($raw['m'] ?? '', ['server', 'browser'], true) ? $raw['m'] : '', 'q' => []];
    foreach ((array) ($raw['q'] ?? []) as $id => $r) {
        if (!is_array($r)) {
            continue;
        }
        $t['q'][(string) $id] = [
            's' => max(0, (int) ($r['s'] ?? 0)), 'v' => max(0, (int) ($r['v'] ?? 0)),
            'a' => isset($r['a']) ? max(0, (int) $r['a']) : null, 'c' => isset($r['c']) ? max(0, (int) $r['c']) : null,
            'n' => max(0, (int) ($r['n'] ?? 0)),
        ];
    }
    if (isset($raw['on']) && is_array($raw['on']) && count($raw['on']) === 2) {
        $t['on'] = [(string) $raw['on'][0], (int) $raw['on'][1]];
    }
    if (isset($raw['p']) && is_scalar($raw['p'])) {
        $t['p'] = (string) $raw['p'];
    }
    if (isset($raw['bt'])) {
        $t['bt'] = (int) $raw['bt'];
    }
    return $t;
}

/* The times as they are kept (nothing empty). */
function timing_pack($t) {
    $q = [];
    foreach ($t['q'] as $id => $r) {
        $e = ['s' => (int) $r['s']];
        foreach (['v', 'n'] as $k) {
            if (!empty($r[$k])) {
                $e[$k] = (int) $r[$k];
            }
        }
        foreach (['a', 'c'] as $k) {
            if ($r[$k] !== null) {
                $e[$k] = (int) $r[$k];
            }
        }
        $q[(string) $id] = $e;
    }
    $out = ['m' => $t['m'], 'q' => $q];
    foreach (['on', 'p', 'bt'] as $k) {
        if (isset($t[$k])) {
            $out[$k] = $t[$k];
        }
    }
    return $out;
}

function &timing_entry(&$t, $id) {
    $id = (string) $id;
    if (!isset($t['q'][$id])) {
        $t['q'][$id] = ['s' => 0, 'v' => 0, 'a' => null, 'c' => null, 'n' => 0];
    }
    return $t['q'][$id];
}

/* The ids of the attempt's questions, in their order. */
function timing_question_ids($attempt) {
    return array_map(function ($q) { return (string) $q['id']; }, array_values((array) ($attempt['questions'] ?? [])));
}

/* The last moment that counts: now, or the end of the exam's time (with its grace). */
function timing_end($attempt, $now) {
    return min((int) $now, (int) $attempt['deadline'] + EXAM_GRACE_SECONDS);
}

/* The answers given, changed or cleared between $before and $after: when (seconds from the start), and how many. */
function timing_note_answers(&$t, $attempt, $before, $after, $now) {
    $at = max(0, timing_end($attempt, $now) - (int) $attempt['started']);
    $before = (array) $before;
    $after = (array) $after;
    foreach ((array) $attempt['questions'] as $q) {
        $id = $q['id'];
        $had = array_key_exists($id, $before);
        $has = array_key_exists($id, $after);
        if ((!$had && !$has) || ($had && $has && (string) $before[$id] === (string) $after[$id])) {
            continue;
        }
        $r = &timing_entry($t, $id);
        if ($has) {
            if ($r['a'] === null) {
                $r['a'] = $at;
            }
            $r['n']++;
        }
        $r['c'] = $at;
        unset($r);
    }
}

/* One question at a time: the question on the screen is left now (its seconds are added). */
function timing_leave(&$t, $attempt, $now) {
    if (empty($t['on'])) {
        return;
    }
    list($id, $since) = $t['on'];
    unset($t['on']);
    $end = timing_end($attempt, $now);
    if ($end > $since && in_array($id, timing_question_ids($attempt), true)) {
        $r = &timing_entry($t, $id);
        $r['s'] += min($end - $since, TIMING_MAX_STEP);
        unset($r);
    }
}

/* One question at a time: the question is on the screen now (a full-screen exam: only while in full screen). */
function timing_active($attempt) {
    if (empty($attempt['lock'])) {
        return true;
    }
    $state = (array) ($attempt['lock_state'] ?? []);
    return !empty($state['in']) && empty($state['away']);
}

/*
 * One question at a time: the times follow the question the student is on (its position). A new question on
 * the screen: the last one's seconds are added and the new one's start; the end page: no question counts.
 * Out of full screen ($attempt not active): no seconds count; the question waits ('p') until the student is back.
 */
function timing_follow(&$t, $attempt, $now) {
    $ids = timing_question_ids($attempt);
    $current = $ids[(int) ($attempt['position'] ?? 0)] ?? null;
    if (!empty($t['on']) && $t['on'][0] === $current) {
        return;
    }
    timing_leave($t, $attempt, $now);
    $waiting = $t['p'] ?? null;
    unset($t['p']);
    if ($current === null || timing_end($attempt, $now) < (int) $now) {
        return;
    }
    if ($waiting !== $current) {
        $r = &timing_entry($t, $current);
        $r['v']++;                                     // shown once more
        unset($r);
    }
    if (timing_active($attempt)) {
        $t['on'] = [$current, (int) $now];
    } else {
        $t['p'] = $current;
    }
}

/* One question at a time: out of full screen (the question is hidden): its seconds stop. */
function timing_pause(&$t, $attempt, $now) {
    if (!empty($t['on'])) {
        $id = $t['on'][0];
        timing_leave($t, $attempt, $now);
        $t['p'] = $id;
    }
}

/* One question at a time: in full screen (the first time, or back): the seconds of the question on the screen go on. */
function timing_resume(&$t, $attempt, $now) {
    if (empty($t['on'])) {
        timing_follow($t, $attempt, $now);
    }
}

/*
 * All questions on one page: the seconds the exam page counted on each question since it last sent them
 * ($raw: JSON {"<question id>": seconds}). Only the attempt's own questions count, and never more seconds in
 * all than have passed since the browser's seconds were last taken: they cannot make the exam longer.
 */
function timing_add_browser(&$t, $attempt, $raw, $now) {
    if (!empty($attempt['one_by_one']) || !is_string($raw) || $raw === '' || strlen($raw) > TIMING_MAX_JSON) {
        return;
    }
    $given = json_decode($raw, true);
    if (!is_array($given)) {
        return;
    }
    $ids = array_flip(timing_question_ids($attempt));
    $add = [];
    $sum = 0;
    foreach ($given as $id => $s) {
        $id = (string) $id;
        if (!isset($ids[$id]) || !(is_int($s) || is_float($s)) || !is_finite((float) $s) || $s < 1) {
            continue;
        }
        $s = (int) min(floor($s), TIMING_MAX_STEP);
        $add[$id] = ($add[$id] ?? 0) + $s;
        $sum += $s;
    }
    if (!$sum) {
        return;
    }
    if ($t['m'] === '') {
        $t['m'] = 'browser';
    }
    $from = max((int) $attempt['started'], (int) ($t['bt'] ?? $attempt['started']));
    $room = max(0, timing_end($attempt, $now) - $from);
    if ($sum > $room) {                    // more than the time that has passed: cut down to it, each in its share
        $left = $room;
        foreach ($add as $id => $s) {
            $add[$id] = min($left, (int) floor($s * $room / $sum));
            $left -= $add[$id];
        }
        $sum = array_sum($add);
    }
    foreach ($add as $id => $s) {
        if ($s > 0) {
            $r = &timing_entry($t, $id);
            $r['s'] += $s;
            unset($r);
        }
    }
    $t['bt'] = $from + $sum;               // seconds not used yet stay for the next report
}

/* -------------------------------------------------------- figures for the admin ---- */

/* Seconds as "4 min 05 s", "45 s", "1 h 02 min". */
function timing_words($seconds) {
    $s = max(0, (int) round($seconds));
    if ($s >= 3600) {
        return sprintf('%d h %02d min', intdiv($s, 3600), intdiv($s % 3600, 60));
    }
    if ($s >= 60) {
        return $s % 60 ? sprintf('%d min %02d s', intdiv($s, 60), $s % 60) : intdiv($s, 60) . ' min';
    }
    return $s . ' s';
}

/* Seconds as a clock: "4:05", "1:02:09". */
function timing_clock($seconds) {
    $s = max(0, (int) round($seconds));
    return $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
}

/*
 * Each question of a finished (or running) attempt, in the order the student had them:
 * [n, id, text, seconds or null, answered at (seconds from the start) or null, changes, visits, result]
 * result: 'right', 'wrong', 'none' (not answered), or '' while the exam runs.
 */
function timing_questions($attempt) {
    $t = timing_of($attempt);
    $answers = (array) $attempt['answers'];
    $done = ($attempt['status'] ?? '') === 'done';
    $rows = [];
    foreach (array_values((array) $attempt['questions']) as $n => $q) {
        $r = $t['q'][(string) $q['id']] ?? null;
        $result = '';
        if ($done) {
            if (!array_key_exists($q['id'], $answers)) {
                $result = 'none';
            } else {
                $given = $answers[$q['id']];
                $ok = $q['type'] === 'fill_blank' ? exam_text_answer_ok($given, $q['answer']) : (int) $given === (int) $q['answer'];
                $result = $ok ? 'right' : 'wrong';
            }
        }
        $seconds = $t['m'] === '' ? null : ($r ? $r['s'] : 0);
        if ($seconds !== null && !empty($t['on']) && $t['on'][0] === (string) $q['id'] && !$done) {
            $seconds += max(0, timing_end($attempt, time()) - $t['on'][1]);   // the question on the screen now
        }
        $rows[] = [
            'n' => $n + 1, 'id' => (string) $q['id'], 'text' => (string) $q['text'], 'marks' => (int) ($q['marks'] ?? 1),
            'seconds' => $seconds, 'answered_at' => $r ? $r['a'] : null, 'changed_at' => $r ? $r['c'] : null,
            'answers' => $r ? $r['n'] : 0, 'visits' => $r ? $r['v'] : 0, 'result' => $result,
        ];
    }
    return $rows;
}

/* How the seconds of an attempt were counted, in words for the admin. */
function timing_method_words($attempt) {
    $m = timing_of($attempt)['m'];
    if ($m === 'server') {
        return 'One question at a time: the server noted when each question was shown and when the student moved on.';
    }
    if ($m === 'browser') {
        return 'All questions on one page: the exam page counted the time on the question being answered (or in view), never more than the time that passed.';
    }
    return 'This exam was taken before times per question were recorded: only the time of the whole exam is known.';
}
