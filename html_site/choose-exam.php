<?php
/*
 * Choose your exam: the student picks their class, then their subject, and gets the open exams sorted by
 * class, section, subject and topic, shown section by section. One file: the page, its data and its script.
 *
 *   choose-exam.php                                   step 1: the class (must be chosen)
 *   choose-exam.php?class=10                          step 2: the subject (must be chosen)
 *   choose-exam.php?class=10&subject=Science          step 3: the exams, section by section and topic by topic
 *   choose-exam.php?class=10&subject=Science&topic=Light      only the exams of one topic
 *   choose-exam.php?json=1&class=…&subject=…&topic=…  the same as JSON (no answers, ever)
 *   choose-exam.php?js=1                              the page's script (instant topic filter, search, last choice)
 *   POST action=class, class=N (1–12)                 a signed-in student puts the chosen class on their account
 *
 * The exams are exactly those the visitor or student may see (exams_public: published, with answers; for a
 * signed-in student those of their board, class and groups). The class comes from the exam's class ("10",
 * "Class 10"; "10 – A", "10A", "10 Section A" is section A of class 10); the topics from the exam's chapter and
 * its questions' topics. "Take this exam" opens exam.php?id=N, which asks to sign in, takes the fee and starts it.
 */

if (isset($_GET['js'])) {
    header('Content-Type: application/javascript; charset=utf-8');
    header('Cache-Control: public, max-age=604800');
    header('X-Content-Type-Options: nosniff');
    echo cx_script();
    exit;
}

require_once __DIR__ . '/site-layout.php';

/* "Maths" and "Mathematics", "Class 10" and "10" are the same (as exam_same in exam-store.php). */
function cx_norm($s) {
    $s = function_exists('mb_strtolower') ? mb_strtolower((string) $s, 'UTF-8') : strtolower((string) $s);
    $s = preg_replace('/^\s*(class|std\.?|standard)\s*/u', '', $s);
    $s = trim(preg_replace('/\s+/u', ' ', $s));
    $alias = ['maths' => 'mathematics', 'math' => 'mathematics', 'sst' => 'social science',
              'social studies' => 'social science', 'gk' => 'general knowledge'];
    return $alias[$s] ?? $s;
}

/* A short key for a topic, for the page's filter (the same in the HTML and the JSON). */
function cx_key($s) {
    return substr(md5(cx_norm($s)), 0, 12);
}

function cx_param($name, $max) {
    $v = $_GET[$name] ?? '';
    return is_string($v) ? form_one_line($v, $max) : '';
}

/* "10 – A", "10-A", "10A", "Class 10 Section A", "10 (A)" → ["10", "A"]; "10" → ["10", ""]; "NEET" → ["NEET", ""]. */
function cx_split_class($s) {
    $s = trim(preg_replace('/\s+/u', ' ', (string) $s));
    $t = trim(preg_replace('/^(class|std\.?|standard)\s*/iu', '', $s));
    if (preg_match('/^(\d{1,2})\s*(?:[-–—\/,:(]\s*)?(?:section\s+|sec\.?\s*)?([a-z])\)?$/iu', $t, $m)) {
        return [$m[1], strtoupper($m[2])];
    }
    return [$t === '' ? $s : $t, ''];
}

function cx_class_label($c) {
    $c = trim((string) $c);
    return $c === '' ? 'Every class' : (ctype_digit($c) ? 'Class ' . (int) $c : $c);
}

/* Whether a listed exam is for the class (an exam with no class is for every class). */
function cx_class_fits($e, $class) {
    $mine = cx_split_class($e['class_level'])[0];
    return trim((string) $e['class_level']) === '' || cx_norm($mine) === cx_norm($class);
}

/* The topics of the questions of these exams: [exam id => [topic => questions]] (only questions with an answer). */
function cx_question_topics($ids) {
    $by = [];
    if (!$ids) {
        return $by;
    }
    $marks = implode(', ', array_fill(0, count($ids), '?'));
    foreach (db_all("SELECT exam_id, topic, COUNT(*) AS n FROM site_questions WHERE exam_id IN ($marks) AND topic <> '' AND answer <> ''
                     GROUP BY exam_id, topic ORDER BY exam_id, topic", array_map('intval', $ids)) as $r) {
        $topic = trim(preg_replace('/\s+/u', ' ', (string) $r['topic']));
        if ($topic === '') {
            continue;
        }
        $id = (int) $r['exam_id'];
        $found = null;
        foreach (array_keys($by[$id] ?? []) as $have) {
            if (cx_norm($have) === cx_norm($topic)) {
                $found = $have;
            }
        }
        $by[$id][$found ?? $topic] = ($by[$id][$found ?? $topic] ?? 0) + (int) $r['n'];
    }
    return $by;
}

/* The groups an exam is only for: [exam id => [group ids]]. */
function cx_exam_groups($ids) {
    $by = [];
    if (!$ids) {
        return $by;
    }
    $marks = implode(', ', array_fill(0, count($ids), '?'));
    foreach (db_all("SELECT id, group_ids FROM site_exams WHERE id IN ($marks) AND group_ids <> ''", array_map('intval', $ids)) as $r) {
        $by[(int) $r['id']] = array_values(array_filter(array_map('intval', explode(',', (string) $r['group_ids']))));
    }
    return $by;
}

/* Adds $value to a list of [value, exams] once ("Maths" = "Mathematics"); returns its key. */
function cx_add(&$list, $value, $label = null) {
    $value = trim((string) $value);
    if ($value === '') {
        return '';
    }
    $k = cx_norm($value);
    if (!isset($list[$k])) {
        $list[$k] = ['value' => $value, 'label' => $label ?? $value, 'exams' => 0];
    }
    return $k;
}

/*
 * Everything the page shows, for the class, subject and topic chosen ("" for not chosen yet). The step is
 * "class" (choose the class), "change-class" (a signed-in student chose another class than their account's),
 * "subject" (choose the subject) or "exams" (the exams, section by section).
 */
function cx_build($me, $class, $subject, $topic) {
    $public = exams_public(null);
    $mine = $me ? exams_public($me) : $public;
    $myClass = $me ? trim((string) $me['class_level']) : '';
    $mySplit = cx_split_class($myClass);
    $mySection = $me ? strtoupper(trim((string) ($me['section'] ?? ''))) : '';
    if ($mySection === '') {
        $mySection = $mySplit[1];
    }
    $out = ['step' => 'class', 'class' => '', 'class_label' => '', 'subject' => '', 'topic' => '', 'count' => 0,
            'me' => $me ? ['signed_in' => true, 'class' => $myClass, 'class_label' => $myClass === '' ? '' : cx_class_label($mySplit[0]),
                           'section' => $mySection, 'board' => (string) $me['board']] : null,
            'classes' => [], 'every_class' => 0, 'subjects' => [], 'every_subject' => 0, 'topics' => [], 'sections' => []];

    // Step 1: the classes (1 to 12, the school's list, the exams' classes), with the exams each has.
    $classes = [];
    foreach (range(1, 12) as $n) {
        cx_add($classes, (string) $n, cx_class_label((string) $n));
    }
    foreach ((school_items()['class'] ?? []) as $c) {
        $c = cx_split_class($c)[0];
        cx_add($classes, $c, cx_class_label($c));
    }
    foreach (array_merge($public, $mine) as $e) {
        $c = cx_split_class($e['class_level'])[0];
        if (trim((string) $e['class_level']) !== '') {
            cx_add($classes, $c, cx_class_label($c));
        }
    }
    $myKey = $myClass === '' ? '' : cx_add($classes, $mySplit[0], cx_class_label($mySplit[0]));
    foreach ($classes as $k => $c) {
        // A signed-in student sees their own class's exams (their groups too); other classes: the open ones.
        $k = (string) $k;   // PHP makes the key "10" the number 10
        $from = $me && $myKey !== '' && $k !== $myKey ? $public : $mine;
        $classes[$k]['exams'] = count(array_filter($from, function ($e) use ($c) {
            return trim((string) $e['class_level']) !== '' && cx_class_fits($e, $c['value']);
        }));
        $classes[$k]['mine'] = $k === $myKey;
    }
    uasort($classes, function ($a, $b) {
        $an = ctype_digit($a['value']);
        $bn = ctype_digit($b['value']);
        if ($an !== $bn) {
            return $an ? -1 : 1;
        }
        return $an ? (int) $a['value'] - (int) $b['value'] : strnatcasecmp($a['value'], $b['value']);
    });
    $out['classes'] = array_values($classes);
    $out['every_class'] = count(array_filter($mine, function ($e) { return trim((string) $e['class_level']) === ''; }));
    if ($class === '') {
        return $out;
    }
    $chosen = cx_split_class($class)[0];
    $out['class'] = $chosen;
    $out['class_label'] = cx_class_label($chosen);
    $preview = array_values(array_filter($public, function ($e) use ($chosen) { return cx_class_fits($e, $chosen); }));
    if ($me && $myClass !== '' && cx_norm($mySplit[0]) !== cx_norm($chosen)) {
        // Exams can only be taken for the class on the account: offer to change it (classes 1 to 12).
        $out['step'] = 'change-class';
        $out['count'] = count($preview);
        $out['can_change'] = ctype_digit($chosen) && (int) $chosen >= 1 && (int) $chosen <= 12;
        return $out;
    }
    $out['can_save'] = $me && $myClass === '' && ctype_digit($chosen) && (int) $chosen >= 1 && (int) $chosen <= 12;
    $fit = array_values(array_filter($mine, function ($e) use ($chosen) { return cx_class_fits($e, $chosen); }));

    // Step 2: the subjects of these exams, then the usual subjects of the class and the school's list.
    $subjects = [];
    foreach ($fit as $e) {
        if (trim((string) $e['subject']) === '') {
            $out['every_subject']++;
            continue;
        }
        $subjects[cx_add($subjects, $e['subject'])]['exams']++;
    }
    foreach (array_merge(exam_usual_subjects($chosen), school_items()['subject'] ?? []) as $s) {
        cx_add($subjects, $s);
    }
    uasort($subjects, function ($a, $b) {
        if (($a['exams'] > 0) !== ($b['exams'] > 0)) {
            return $a['exams'] > 0 ? -1 : 1;
        }
        return strnatcasecmp($a['value'], $b['value']);
    });
    $out['subjects'] = array_values($subjects);
    if ($subject === '') {
        $out['step'] = 'subject';
        $out['count'] = count($fit);
        return $out;
    }
    $out['step'] = 'exams';
    $out['subject'] = $subject;
    foreach ($subjects as $s) {
        if (cx_norm($s['value']) === cx_norm($subject)) {
            $out['subject'] = $s['value'];   // as the exams spell it
        }
    }

    // Step 3: the exams of the subject (and those for every subject), their topics and sections.
    $shown = array_values(array_filter($fit, function ($e) use ($subject) {
        return trim((string) $e['subject']) === '' || cx_norm($e['subject']) === cx_norm($subject);
    }));
    $ids = array_map(function ($e) { return (int) $e['id']; }, $shown);
    $qTopics = cx_question_topics($ids);
    $groupsOf = cx_exam_groups($ids);
    $groupNames = [];
    if ($me && $groupsOf) {
        $myGroups = groups_of($me['email']);
        foreach (db_all('SELECT id, name FROM site_groups') as $g) {
            if (in_array((int) $g['id'], $myGroups, true)) {
                $groupNames[(int) $g['id']] = (string) $g['name'];
            }
        }
    }
    $done = [];
    if ($me) {
        foreach (results_for($me['email']) as $r) {
            $id = (int) $r['Exam ID'];
            $done[$id]['times'] = ($done[$id]['times'] ?? 0) + 1;
            $done[$id]['best'] = max($done[$id]['best'] ?? 0, (float) $r['Percent']);
        }
    }
    $topics = [];
    $cards = [];
    foreach ($shown as $e) {
        $id = (int) $e['id'];
        $list = [];
        if (trim((string) $e['chapter']) !== '') {
            $list[cx_norm($e['chapter'])] = ['label' => trim((string) $e['chapter']), 'questions' => 0, 'chapter' => true];
        }
        foreach ($qTopics[$id] ?? [] as $t => $n) {
            $k = cx_norm($t);
            if (isset($list[$k])) {
                $list[$k]['questions'] += $n;
            } else {
                $list[$k] = ['label' => $t, 'questions' => $n, 'chapter' => false];
            }
        }
        $keys = [];
        foreach ($list as $t) {
            $k = cx_add($topics, $t['label']);
            $topics[$k]['exams']++;
            $keys[] = cx_key($t['label']);
        }
        list($eClass, $eSection) = cx_split_class($e['class_level']);
        $cards[] = [
            'id' => $id, 'title' => $e['title'], 'board' => $e['board'], 'class_level' => $e['class_level'],
            'class_label' => trim((string) $e['class_level']) === '' ? 'Every class' : cx_class_label($eClass), 'section' => $eSection,
            'subject' => $e['subject'], 'chapter' => $e['chapter'],
            'description' => function_exists('mb_strimwidth') ? mb_strimwidth((string) $e['description'], 0, 160, '…', 'UTF-8') : substr((string) $e['description'], 0, 160),
            'duration' => (int) $e['duration'], 'questions' => (int) $e['questions'], 'marks' => $e['marks'], 'negative' => (float) $e['negative'],
            'fee' => (int) $e['fee'], 'fee_text' => $e['fee_text'], 'url' => $e['url'],
            'topics' => array_values(array_map(function ($t) { return ['label' => $t['label'], 'key' => cx_key($t['label']),
                                                                       'questions' => $t['questions'], 'chapter' => $t['chapter']]; }, $list)),
            'keys' => $keys,
            'groups' => array_values(array_intersect_key($groupNames, array_flip($groupsOf[$id] ?? []))),
            'only_groups' => !empty($groupsOf[$id]),
            'done' => isset($done[$id]) ? ['times' => $done[$id]['times'], 'best' => round($done[$id]['best'], 1)] : null,
        ];
    }
    uasort($topics, function ($a, $b) { return strnatcasecmp($a['value'], $b['value']); });
    $out['topics'] = array_values(array_map(function ($t) { return ['value' => $t['value'], 'key' => cx_key($t['value']), 'exams' => $t['exams']]; }, $topics));
    if ($topic !== '') {
        $out['topic'] = $topic;
        foreach ($topics as $t) {
            if (cx_norm($t['value']) === cx_norm($topic)) {
                $out['topic'] = $t['value'];
            }
        }
        $cards = array_values(array_filter($cards, function ($c) use ($topic) { return in_array(cx_key($topic), $c['keys'], true); }));
    }
    $out['count'] = count($cards);

    // The sections: your section, your groups, the whole class, other sections, then exams for every class;
    // in each, a group for each chapter, then the whole subject, then the exams for every subject.
    $classLabel = cx_class_label($chosen);
    $sections = [];
    foreach ($cards as $c) {
        if ($c['only_groups']) {
            $key = 'group';
            $label = $c['groups'] ? 'Only for your group: ' . implode(', ', $c['groups']) : 'Only for your group';
            $order = 2;
        } elseif (trim((string) $c['class_level']) === '') {
            list($key, $label, $order) = ['every', 'Open to every class', 9];
        } elseif ($c['section'] !== '') {
            $key = 'section-' . $c['section'];
            $yours = $mySection !== '' && $c['section'] === $mySection;
            $label = $classLabel . ' · Section ' . $c['section'] . ($yours ? ' (your section)' : '');
            $order = $yours ? 1 : 5;
        } else {
            list($key, $label, $order) = ['all', $classLabel . ' · all sections', 3];
        }
        if (!isset($sections[$key])) {
            $sections[$key] = ['key' => $key, 'label' => $label, 'order' => $order, 'groups' => []];
        }
        if (trim((string) $c['subject']) === '') {
            list($gKey, $gLabel, $gOrder) = ['every-subject', 'Every subject', 3];
        } elseif (trim((string) $c['chapter']) === '') {
            list($gKey, $gLabel, $gOrder) = ['whole', 'The whole subject', 2];
        } else {
            list($gKey, $gLabel, $gOrder) = ['t-' . cx_key($c['chapter']), trim((string) $c['chapter']), 1];
        }
        if (!isset($sections[$key]['groups'][$gKey])) {
            $sections[$key]['groups'][$gKey] = ['key' => $gKey, 'label' => $gLabel, 'order' => $gOrder, 'exams' => []];
        }
        $sections[$key]['groups'][$gKey]['exams'][] = $c;
    }
    uasort($sections, function ($a, $b) { return $a['order'] - $b['order'] ?: strnatcasecmp($a['label'], $b['label']); });
    foreach ($sections as $k => $s) {
        uasort($s['groups'], function ($a, $b) { return $a['order'] - $b['order'] ?: strnatcasecmp($a['label'], $b['label']); });
        foreach ($s['groups'] as $g => $grp) {
            usort($grp['exams'], function ($a, $b) { return strnatcasecmp($a['title'], $b['title']); });
            $s['groups'][$g] = $grp;
        }
        $s['groups'] = array_values($s['groups']);
        $sections[$k] = $s;
    }
    $out['sections'] = array_values($sections);
    return $out;
}

function cx_n($n, $word = 'exam') {
    return (int) $n . ' ' . $word . ((int) $n === 1 ? '' : 's');
}

function cx_url($class = '', $subject = '', $topic = '') {
    $q = array_filter(['class' => $class, 'subject' => $subject, 'topic' => $topic], 'strlen');
    return 'choose-exam.php' . ($q ? '?' . http_build_query($q, '', '&amp;', PHP_QUERY_RFC3986) : '');
}

/* ------------------------------------------------------------------ a signed-in student's class ---- */

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $me = student_current();
    if (!$me || !student_csrf_ok() || ($_POST['action'] ?? '') !== 'class') {
        site_flash('That page had expired. Please choose your class again.');
        site_redirect('choose-exam.php');
    }
    $new = form_one_line($_POST['class'] ?? '', 20);
    if (!ctype_digit($new) || (int) $new < 1 || (int) $new > 12) {
        site_flash('Please choose a class from 1 to 12.');
        site_redirect('choose-exam.php');
    }
    $new = (string) (int) $new;
    try {
        $row = student_set_choice($me['email'], ['board' => $me['board'], 'class_level' => $new, 'subject' => '', 'chapter' => ''],
                                  true, (string) $me['class_level']);
    } catch (DbUnavailable | PDOException $e) {
        $row = null;
    }
    site_flash($row ? 'Saved: your account is now for ' . cx_class_label($new) . '. Now choose your subject.'
                    : 'Your class could not be saved. Please try again.');
    site_redirect('choose-exam.php?class=' . rawurlencode($new));
}

/* --------------------------------------------------------------------------------------- data ---- */

$class = cx_param('class', 40);
$subject = $class === '' ? '' : cx_param('subject', 100);
$topic = $subject === '' ? '' : cx_param('topic', 100);
$broken = false;
try {
    $me = student_current();
    $data = cx_build($me, $class, $subject, $topic);
} catch (DbUnavailable | PDOException $e) {
    $broken = true;
    $me = null;
    $data = cx_build_empty();
}

function cx_build_empty() {
    return ['step' => 'class', 'class' => '', 'class_label' => '', 'subject' => '', 'topic' => '', 'count' => 0, 'me' => null,
            'classes' => [], 'every_class' => 0, 'subjects' => [], 'every_subject' => 0, 'topics' => [], 'sections' => []];
}

if (isset($_GET['json'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if ($broken) {
        http_response_code(503);
        echo json_encode(['ok' => false, 'error' => 'The exams cannot be shown right now. Please try again later.']);
        exit;
    }
    $json = $data;
    foreach ($json['sections'] as $i => $s) {
        unset($json['sections'][$i]['order']);
        foreach ($s['groups'] as $j => $g) {
            unset($json['sections'][$i]['groups'][$j]['order']);
            foreach ($g['exams'] as $n => $e) {
                unset($json['sections'][$i]['groups'][$j]['exams'][$n]['keys'], $json['sections'][$i]['groups'][$j]['exams'][$n]['only_groups']);
            }
        }
    }
    echo json_encode(['ok' => true] + $json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/* --------------------------------------------------------------------------------------- page ---- */

$step = $data['step'];
$flash = site_flash();
if ($class === '') {
    $GLOBALS['page_public'] = true;   // search engines may list the first step, not every choice
}
page_start($step === 'exams' ? $data['class_label'] . ' ' . $data['subject'] . ' exams' : 'Choose your exam', 'exams', '',
           'Choose your class and subject: the exams of Student Cart Online sorted by class, section, subject and topic.');
$myClass = $data['me']['class'] ?? '';
$stepNo = ['class' => 1, 'change-class' => 1, 'subject' => 2, 'exams' => 3][$step];
?>
    <style>
      .cx-steps { display: flex; flex-wrap: wrap; gap: 8px; list-style: none; padding: 0; margin: 0 0 20px; }
      .cx-steps li { display: flex; align-items: center; gap: 8px; padding: 6px 14px 6px 6px; border-radius: 999px; background: #fff; border: 1px solid var(--line); font-weight: 600; font-size: .92rem; color: var(--muted); }
      .cx-steps li b { display: grid; place-items: center; width: 26px; height: 26px; border-radius: 50%; background: var(--line); color: var(--ink); font-size: .85rem; }
      .cx-steps li.is-done b { background: var(--green); color: #fff; }
      .cx-steps li.is-now { color: var(--brand-dark); border-color: var(--brand); }
      .cx-steps li.is-now b { background: var(--brand); color: #fff; }
      .cx-step { margin: 0 0 20px; }
      .cx-step h2 { font-size: 1.15rem; margin: 0 0 6px; }
      .cx-step .choice-pick-list { margin-top: 12px; }
      .cx-chosen { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 14px; }
      .cx-chosen h2 { margin: 0; }
      .cx-chosen strong { color: var(--brand-dark); }
      .pick-btn .cx-n { display: inline-block; min-width: 22px; margin-left: 2px; padding: 0 6px; border-radius: 999px; background: var(--brand-soft); color: var(--brand-dark); font-size: .8rem; text-align: center; }
      .pick-btn.is-active .cx-n { background: rgba(255, 255, 255, .25); color: #fff; }
      .pick-btn.is-empty { opacity: .72; }
      .pick-btn .cx-mine { font-size: .78rem; font-weight: 700; color: var(--green); margin-left: 2px; }
      .pick-btn.is-active .cx-mine { color: #fff; }
      .cx-tools { display: flex; flex-wrap: wrap; gap: 10px 16px; align-items: flex-end; margin: 14px 0 0; }
      .cx-tools .field { margin: 0; flex: 1 1 220px; max-width: 360px; }
      .cx-section { margin: 28px 0 0; }
      .cx-section > h2 { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 10px; font-size: 1.3rem; padding: 0 0 8px; border-bottom: 3px solid var(--brand-soft); margin: 0 0 4px; }
      .cx-section > h2 .small { font-weight: 600; }
      .cx-group > h3 { font-size: 1.02rem; margin: 18px 0 10px; color: var(--brand-dark); }
      .cx-group > h3 .small { font-weight: 600; }
      .cx-done { display: inline-block; margin: 0 0 8px; font-size: .86rem; font-weight: 700; color: #0e7a50; }
      .exam .cx-topics { margin: -2px 0 8px; }
      .exam .cx-topics .tag { font-weight: 600; }
      .exam .cx-topics .tag.is-match { outline: 2px solid #5b36c4; }
    </style>
    <section class="page-head"><div class="container">
      <h1>Choose your exam</h1>
      <p>First choose your class, then your subject. Your exams are sorted by class, section, subject and topic.</p>
    </div></section>
    <section class="section"><div class="container" data-cx data-cx-class="<?= h($data['class']) ?>" data-cx-class-label="<?= h($data['class_label']) ?>"
      data-cx-subject="<?= h($data['subject']) ?>" data-cx-step="<?= h($step) ?>">
      <?php if ($flash): ?><p class="notice notice-info" role="status"><?= h($flash) ?></p><?php endif; ?>
      <?php if ($broken): ?><p class="notice admin-error" role="alert">The exams cannot be shown right now. Please try again in a few minutes.</p><?php endif; ?>
      <ol class="cx-steps" aria-label="Steps">
        <?php foreach ([1 => 'Your class', 2 => 'Your subject', 3 => 'Your exams'] as $n => $label): ?>
        <li class="<?= $n < $stepNo ? 'is-done' : ($n === $stepNo ? 'is-now' : '') ?>"<?= $n === $stepNo ? ' aria-current="step"' : '' ?>><b><?= $n < $stepNo ? '✓' : $n ?></b><?= $label ?></li>
        <?php endforeach; ?>
      </ol>
      <?php if (!$data['me'] && !$broken): ?>
      <p class="notice notice-info">You can look at every exam. To take one, <a href="register.html">register free</a> with your class, or <a href="login.html">log in</a>.</p>
      <?php endif; ?>

      <?php if ($step === 'change-class'): ?>
      <div class="card cx-step" id="step-change" role="region" aria-label="Your class">
        <h2>Your account is for <?= h($data['me']['class_label']) ?></h2>
        <p>You chose <strong><?= h($data['class_label']) ?></strong>. You can take only the exams for the class on your account.
          <?= h($data['class_label']) ?> has <strong><?= (int) $data['count'] ?></strong> open exam<?= $data['count'] == 1 ? '' : 's' ?>.</p>
        <?php if (!empty($data['can_change'])): ?>
        <form method="post" action="choose-exam.php" class="btn-row" style="margin:0">
          <?= site_csrf_field() ?><input type="hidden" name="action" value="class"><input type="hidden" name="class" value="<?= h($data['class']) ?>">
          <button class="btn btn-primary" type="submit">Yes, my class is <?= h($data['class_label']) ?></button>
          <a class="btn btn-ghost" href="<?= cx_url(cx_split_class($myClass)[0]) ?>">No, keep <?= h($data['me']['class_label']) ?></a>
        </form>
        <?php else: ?>
        <p class="btn-row" style="margin:0"><a class="btn btn-primary" href="<?= cx_url(cx_split_class($myClass)[0]) ?>">Show the exams for <?= h($data['me']['class_label']) ?></a>
          <a class="btn btn-ghost" href="student.php#my-class">Change my class on my account</a></p>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <?php if ($stepNo === 1): ?>
      <div class="card cx-step" id="step-class">
        <h2><?= $step === 'change-class' ? 'Or choose another class' : '1. Choose your class' ?></h2>
        <p class="muted" style="margin:0">Choose the class you study in. The number shows how many exams it has<?=
          $data['every_class'] ? ' (and ' . cx_n($data['every_class']) . ' open to every class)' : '' ?>.</p>
        <?php if ($myClass !== '' && $step === 'class'): ?>
        <p class="btn-row" style="margin:14px 0 0"><a class="btn btn-primary" href="<?= cx_url($data['me']['class_label'] !== '' ? cx_split_class($myClass)[0] : '') ?>">Continue with my class: <?= h($data['me']['class_label']) ?></a></p>
        <?php endif; ?>
        <p class="small muted" data-cx-last hidden style="margin:14px 0 0"></p>
        <div class="choice-pick-list" role="list" aria-label="Classes">
          <?php foreach ($data['classes'] as $c): $active = $data['class'] !== '' && cx_norm($c['value']) === cx_norm($data['class']); ?>
          <a role="listitem" class="btn btn-light btn-sm pick-btn<?= $active ? ' is-active' : '' ?><?= $c['exams'] ? '' : ' is-empty' ?>" href="<?= cx_url($c['value']) ?>"<?= $active ? ' aria-current="true"' : '' ?>>
            <?= h($c['label']) ?> <span class="cx-n"><span class="visually-hidden">(</span><?= (int) $c['exams'] ?><span class="visually-hidden"> <?= (int) $c['exams'] === 1 ? 'exam' : 'exams' ?>)</span></span><?= !empty($c['mine']) ? ' <span class="cx-mine">your class</span>' : '' ?></a>
          <?php endforeach; ?>
        </div>
      </div>
      <?php else: ?>
      <div class="card cx-step cx-chosen">
        <h2>1. Class: <strong><?= h($data['class_label']) ?></strong></h2>
        <a class="small" href="choose-exam.php">Change class</a>
      </div>
      <?php endif; ?>

      <?php if ($step === 'subject'): ?>
      <div class="card cx-step" id="step-subject">
        <h2>2. Choose your subject</h2>
        <p class="muted" style="margin:0"><?= h($data['class_label']) ?> has <?= cx_n($data['count']) ?> open to you.
          The number shows how many exams each subject has<?= $data['every_subject'] ? '; ' . cx_n($data['every_subject']) . ' for every subject ' .
          ($data['every_subject'] == 1 ? 'is' : 'are') . ' shown with each subject' : '' ?>.</p>
        <?php if (!empty($data['can_save'])): ?>
        <form method="post" action="choose-exam.php" class="small" style="margin:10px 0 0">
          <?= site_csrf_field() ?><input type="hidden" name="action" value="class"><input type="hidden" name="class" value="<?= h($data['class']) ?>">
          Your account has no class yet. <button class="btn-link small" type="submit">Save <?= h($data['class_label']) ?> as my class</button>
        </form>
        <?php endif; ?>
        <div class="choice-pick-list" role="list" aria-label="Subjects">
          <?php foreach ($data['subjects'] as $s): ?>
          <a role="listitem" class="btn btn-light btn-sm pick-btn<?= $s['exams'] ? '' : ' is-empty' ?>" href="<?= cx_url($data['class'], $s['value']) ?>">
            <?= h($s['value']) ?> <span class="cx-n"><span class="visually-hidden">(</span><?= (int) $s['exams'] ?><span class="visually-hidden"> <?= (int) $s['exams'] === 1 ? 'exam' : 'exams' ?>)</span></span></a>
          <?php endforeach; ?>
        </div>
      </div>
      <?php elseif ($step === 'exams'): ?>
      <div class="card cx-step cx-chosen">
        <h2>2. Subject: <strong><?= h($data['subject']) ?></strong></h2>
        <a class="small" href="<?= cx_url($data['class']) ?>">Change subject</a>
      </div>
      <?php endif; ?>

      <?php if ($step === 'exams'): ?>
      <div class="cx-step" id="step-exams">
        <h2 class="section-title" style="text-align:left;margin:8px 0 4px">3. Your exams: <?= h($data['class_label'] . ' · ' . $data['subject']) ?></h2>
        <p class="muted" style="margin:0" data-cx-sum><?= (int) $data['count'] ?> exam<?= $data['count'] == 1 ? '' : 's' ?><?= $data['topic'] !== '' ? ' on ' . h($data['topic']) : '' ?>, sorted by section and topic.</p>
        <?php if ($data['topics']): ?>
        <div class="choice-pick" style="margin:14px 0 0">
          <p class="choice-pick-title">Topic</p>
          <div class="choice-pick-list" role="list" aria-label="Topics" data-cx-topics>
            <?php $all = $data['topic'] === ''; ?>
            <a role="listitem" class="btn btn-light btn-sm pick-btn<?= $all ? ' is-active' : '' ?>" data-cx-topic="" href="<?= cx_url($data['class'], $data['subject']) ?>"<?= $all ? ' aria-current="true"' : '' ?>>All topics</a>
            <?php foreach ($data['topics'] as $t): $active = !$all && cx_norm($t['value']) === cx_norm($data['topic']); ?>
            <a role="listitem" class="btn btn-light btn-sm pick-btn<?= $active ? ' is-active' : '' ?>" data-cx-topic="<?= h($t['key']) ?>" href="<?= cx_url($data['class'], $data['subject'], $t['value']) ?>"<?= $active ? ' aria-current="true"' : '' ?>>
              <?= h($t['value']) ?> <span class="cx-n"><span class="visually-hidden">(</span><?= (int) $t['exams'] ?><span class="visually-hidden"> <?= (int) $t['exams'] === 1 ? 'exam' : 'exams' ?>)</span></span></a>
            <?php endforeach; ?>
          </div>
        </div>
        <?php endif; ?>
        <div class="cx-tools" data-cx-tools hidden>
          <div class="field"><label for="cx-search">Search these exams</label><input type="search" id="cx-search" data-cx-search placeholder="Exam name or topic" autocomplete="off"></div>
        </div>
        <?php if (!$data['sections']): ?>
        <div class="card" style="margin-top:20px"><p style="margin:0">No exam for <?= h($data['class_label'] . ' · ' . $data['subject']) ?><?= $data['topic'] !== '' ? ' on ' . h($data['topic']) : '' ?> yet.
          New exams are added regularly – please check again soon<?= $data['topic'] !== '' ? ', or choose <a href="' . cx_url($data['class'], $data['subject']) . '">All topics</a>' : ', or <a href="' . cx_url($data['class']) . '">choose another subject</a>' ?>.</p></div>
        <?php endif; ?>
        <p class="card muted" data-cx-none hidden style="margin-top:20px">No exam matches your search.</p>
        <?php foreach ($data['sections'] as $s): $n = array_sum(array_map(function ($g) { return count($g['exams']); }, $s['groups'])); ?>
        <section class="cx-section" data-cx-section aria-labelledby="cx-s-<?= h($s['key']) ?>">
          <h2 id="cx-s-<?= h($s['key']) ?>"><?= h($s['label']) ?> <span class="small muted" data-cx-count><?= $n ?> exam<?= $n == 1 ? '' : 's' ?></span></h2>
          <?php foreach ($s['groups'] as $g): ?>
          <div class="cx-group" data-cx-group>
            <h3><?= $g['key'] === 'whole' || $g['key'] === 'every-subject' ? h($g['label']) : 'Topic: ' . h($g['label']) ?>
              <span class="small muted" data-cx-count><?= count($g['exams']) ?> exam<?= count($g['exams']) == 1 ? '' : 's' ?></span></h3>
            <div class="grid grid-3">
              <?php foreach ($g['exams'] as $e): ?>
              <article class="card exam" data-cx-exam data-cx-keys="<?= h(implode(' ', $e['keys'])) ?>"
                data-cx-text="<?= h(cx_norm($e['title'] . ' ' . $e['chapter'] . ' ' . implode(' ', array_column($e['topics'], 'label')))) ?>">
                <div>
                  <?php if ($e['board'] !== ''): ?><span class="tag tag-green"><?= h($e['board']) ?></span><?php endif; ?>
                  <span class="tag tag-orange"><?= h($e['class_label'] . ($e['section'] !== '' ? ' – ' . $e['section'] : '')) ?></span>
                  <span class="tag"><?= h($e['subject'] !== '' ? $e['subject'] : 'Every subject') ?></span>
                </div>
                <h3><?= h($e['title']) ?></h3>
                <?php if ($e['chapter'] !== ''): ?><p class="small muted exam-chapter">Chapter: <?= h($e['chapter']) ?></p><?php endif; ?>
                <?php $qt = array_values(array_filter($e['topics'], function ($t) { return $t['questions'] > 0; })); if ($qt): ?>
                <p class="cx-topics" aria-label="Topics in this exam"><?php foreach (array_slice($qt, 0, 6) as $t): ?><span class="tag tag-topic<?= $data['topic'] !== '' && $t['key'] === cx_key($data['topic']) ? ' is-match' : '' ?>" data-cx-tag="<?= h($t['key']) ?>"><?= h($t['label']) ?> · <?= (int) $t['questions'] ?></span><?php endforeach; ?><?= count($qt) > 6 ? '<span class="small muted">+' . (count($qt) - 6) . ' more</span>' : '' ?></p>
                <?php endif; ?>
                <div class="meta">
                  <span>⏱️ <?= (int) $e['duration'] ?> min</span><span>❓ <?= cx_n($e['questions'], 'question') ?></span>
                  <?php if ($e['marks']): ?><span>🏅 <?= h(fmt_num($e['marks'])) ?> mark<?= (float) $e['marks'] == 1 ? '' : 's' ?></span><?php endif; ?>
                  <?php if ($e['negative'] > 0): ?><span>➖ <?= h(fmt_num($e['negative'])) ?> per wrong answer</span><?php endif; ?>
                  <span<?= $e['fee'] > 0 ? ' class="exam-fee"' : '' ?>><?= $e['fee'] > 0 ? '💳 ' . h($e['fee_text']) : 'Free' ?></span>
                </div>
                <?php if ($e['description'] !== ''): ?><p class="muted"><?= h($e['description']) ?></p><?php endif; ?>
                <?php if ($e['done']): ?><span class="cx-done">✔ Taken <?= (int) $e['done']['times'] ?>× · best <?= h(fmt_num($e['done']['best'])) ?>%</span><?php endif; ?>
                <a class="btn btn-primary btn-sm" href="<?= h($e['url']) ?>"><?= $e['done'] ? 'Open this exam again' : ($data['me'] ? 'Take this exam' : 'See this exam') ?></a>
              </article>
              <?php endforeach; ?>
            </div>
          </div>
          <?php endforeach; ?>
        </section>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div></section>
    <script src="choose-exam.php?js=<?= h(substr(md5((string) @filemtime(__FILE__)), 0, 8)) ?>" defer></script>
<?php
page_end();

/* ----------------------------------------------------------------------------------- script ---- */

/*
 * The page works without it. With it: the topic buttons and the search box show and hide the exams at once
 * (the address changes too, so the page can be shared), and the first step offers the last class and subject.
 */
function cx_script() {
    return <<<'JS'
(function () {
  "use strict";
  var box = document.querySelector("[data-cx]");
  if (!box) return;
  var store = null;
  try { store = window.localStorage; } catch (e) { store = null; }
  var step = box.getAttribute("data-cx-step");

  // The last choice: kept when the exams are shown, offered on the first step.
  if (step === "exams" && store) {
    try {
      store.setItem("cx-last", JSON.stringify({ label: box.getAttribute("data-cx-class-label") + " · " + box.getAttribute("data-cx-subject"),
        url: "choose-exam.php?class=" + encodeURIComponent(box.getAttribute("data-cx-class")) + "&subject=" + encodeURIComponent(box.getAttribute("data-cx-subject")) }));
    } catch (e) { /* private mode */ }
  }
  var last = box.querySelector("[data-cx-last]");
  if (last && store && step === "class") {
    var saved = null;
    try { saved = JSON.parse(store.getItem("cx-last") || "null"); } catch (e) { saved = null; }
    if (saved && typeof saved.url === "string" && /^choose-exam\.php\?class=/.test(saved.url) && typeof saved.label === "string") {
      last.textContent = "Last time: ";
      var a = document.createElement("a");
      a.href = saved.url;
      a.textContent = saved.label;
      last.appendChild(a);
      last.hidden = false;
    }
  }
  if (step !== "exams") return;

  var cards = Array.prototype.slice.call(box.querySelectorAll("[data-cx-exam]"));
  var topics = box.querySelector("[data-cx-topics]");
  var tools = box.querySelector("[data-cx-tools]");
  var search = box.querySelector("[data-cx-search]");
  var none = box.querySelector("[data-cx-none]");
  var sum = box.querySelector("[data-cx-sum]");
  if (!cards.length) return;
  if (tools && cards.length > 3) tools.hidden = false;
  var topic = "";
  var active = topics && topics.querySelector(".is-active");
  if (active) topic = active.getAttribute("data-cx-topic") || "";
  var plural = function (n) { return n + (n === 1 ? " exam" : " exams"); };
  var norm = function (s) { return String(s || "").toLowerCase().replace(/\s+/g, " ").trim(); };

  var apply = function () {
    var words = search ? norm(search.value).split(" ").filter(Boolean) : [];
    var shown = 0;
    cards.forEach(function (c) {
      var keys = (c.getAttribute("data-cx-keys") || "").split(" ");
      var text = c.getAttribute("data-cx-text") || "";
      var ok = (!topic || keys.indexOf(topic) !== -1) && words.every(function (w) { return text.indexOf(w) !== -1; });
      c.hidden = !ok;
      Array.prototype.forEach.call(c.querySelectorAll("[data-cx-tag]"), function (t) {
        t.classList.toggle("is-match", !!topic && t.getAttribute("data-cx-tag") === topic);
      });
      if (ok) shown++;
    });
    Array.prototype.forEach.call(box.querySelectorAll("[data-cx-group], [data-cx-section]"), function (g) {
      var n = g.querySelectorAll("[data-cx-exam]:not([hidden])").length;
      g.hidden = n === 0;
      var count = g.querySelector("[data-cx-count]");
      if (count) count.textContent = plural(n);
    });
    if (none) none.hidden = shown > 0;
    if (sum) {
      var name = active && topic ? active.firstChild.textContent.trim() : "";
      sum.textContent = plural(shown) + (name ? " on " + name : "") + (words.length ? " matching your search" : "") + ", sorted by section and topic.";
    }
  };

  // The topic buttons: every exam of the subject is in the page, so a topic only hides the others.
  if (topics && box.querySelectorAll("[data-cx-exam]").length && !topic) {
    topics.addEventListener("click", function (e) {
      var b = e.target.closest && e.target.closest("[data-cx-topic]");
      if (!b || e.ctrlKey || e.metaKey || e.shiftKey || e.button) return;
      e.preventDefault();
      Array.prototype.forEach.call(topics.querySelectorAll("[data-cx-topic]"), function (x) {
        x.classList.toggle("is-active", x === b);
        if (x === b) x.setAttribute("aria-current", "true"); else x.removeAttribute("aria-current");
      });
      active = b;
      topic = b.getAttribute("data-cx-topic") || "";
      if (window.history && history.replaceState) history.replaceState(null, "", b.getAttribute("href"));
      apply();
    });
  }
  if (search) search.addEventListener("input", apply);
})();
JS;
}
