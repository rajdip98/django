<?php
/*
 * Teacher Enterprise Module: input validation. Every API action reads its
 * fields through these functions; a bad value stops the action with a
 * plain message (HTTP 422) before anything is written.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);   // a library file, never a page of its own
    exit;
}

/* Text: trimmed, control characters removed (new lines kept when $multiline). */
function tm_v_text(array $in, string $key, int $min, int $max, bool $required = true, bool $multiline = false, string $label = ''): ?string
{
    $label = $label !== '' ? $label : ucfirst(str_replace('_', ' ', $key));
    $raw = $in[$key] ?? null;
    if (is_array($raw)) {
        throw new TmValidationError($label . ' is not valid.', $key);
    }
    $value = trim((string) $raw);
    $value = $multiline
        ? preg_replace('/[^\P{C}\n\t]/u', '', str_replace("\r\n", "\n", $value))
        : preg_replace('/\p{C}/u', '', $value);
    if ($value === null) {
        throw new TmValidationError($label . ' is not valid text.', $key);
    }
    if ($value === '') {
        if ($required) {
            throw new TmValidationError($label . ' is required.', $key);
        }
        return null;
    }
    $len = mb_strlen($value);
    if ($len < $min) {
        throw new TmValidationError($label . ' must have at least ' . $min . ' characters.', $key);
    }
    if ($len > $max) {
        throw new TmValidationError($label . ' can have at most ' . $max . ' characters.', $key);
    }
    return $value;
}

function tm_v_int(array $in, string $key, int $min, int $max, ?int $default = null, string $label = ''): int
{
    $label = $label !== '' ? $label : ucfirst(str_replace('_', ' ', $key));
    $raw = $in[$key] ?? null;
    if (($raw === null || $raw === '') && $default !== null) {
        return $default;
    }
    if (is_int($raw)) {
        $value = $raw;
    } elseif (is_string($raw) && preg_match('/^-?\d{1,15}$/', trim($raw))) {
        $value = (int) trim($raw);
    } else {
        throw new TmValidationError($label . ' must be a whole number.', $key);
    }
    if ($value < $min || $value > $max) {
        throw new TmValidationError($label . ' must be between ' . $min . ' and ' . $max . '.', $key);
    }
    return $value;
}

function tm_v_id(array $in, string $key, string $label = ''): int
{
    return tm_v_int($in, $key, 1, PHP_INT_MAX, null, $label !== '' ? $label : 'The item');
}

/* A list of ids (ids[]=1&ids[]=2 or "1,2"). */
function tm_v_ids(array $in, string $key, int $max = 200): array
{
    $raw = $in[$key] ?? [];
    if (is_string($raw)) {
        $raw = $raw === '' ? [] : explode(',', $raw);
    }
    if (!is_array($raw)) {
        throw new TmValidationError('Choose at least one item.', $key);
    }
    $ids = [];
    foreach ($raw as $v) {
        if (!preg_match('/^\d{1,18}$/', trim((string) $v)) || (int) $v < 1) {
            throw new TmValidationError('The list of items is not valid.', $key);
        }
        $ids[(int) $v] = (int) $v;
    }
    if (!$ids) {
        throw new TmValidationError('Choose at least one item.', $key);
    }
    if (count($ids) > $max) {
        throw new TmValidationError('Choose at most ' . $max . ' items at a time.', $key);
    }
    return array_values($ids);
}

function tm_v_enum(array $in, string $key, array $allowed, ?string $default = null, string $label = ''): string
{
    $label = $label !== '' ? $label : ucfirst(str_replace('_', ' ', $key));
    $raw = $in[$key] ?? null;
    if (($raw === null || $raw === '') && $default !== null) {
        return $default;
    }
    $value = is_string($raw) ? $raw : (is_scalar($raw) ? (string) $raw : '');
    if (!in_array($value, $allowed, true)) {
        throw new TmValidationError($label . ' must be one of: ' . implode(', ', $allowed) . '.', $key);
    }
    return $value;
}

function tm_v_bool(array $in, string $key): bool
{
    $raw = $in[$key] ?? false;
    if (is_bool($raw)) {
        return $raw;
    }
    return in_array(strtolower(trim((string) $raw)), ['1', 'true', 'on', 'yes'], true);
}

function tm_v_email(array $in, string $key, bool $required = true): ?string
{
    $value = tm_v_text($in, $key, 3, 191, $required, false, 'Email');
    if ($value === null) {
        return null;
    }
    $value = strtolower($value);
    if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
        throw new TmValidationError('The email address is not valid.', $key);
    }
    return $value;
}

function tm_v_password(array $in, string $key): string
{
    $raw = $in[$key] ?? '';
    if (!is_string($raw) || strlen($raw) < 10 || strlen($raw) > 200) {
        throw new TmValidationError('The password must have 10 to 200 characters.', $key);
    }
    if (!preg_match('/[A-Za-z]/', $raw) || !preg_match('/\d/', $raw)) {
        throw new TmValidationError('The password must contain letters and numbers.', $key);
    }
    return $raw;
}

/* "10", "10.5", "1,000.25" rupees -> paise. */
function tm_v_rupees(array $in, string $key, int $minPaise, int $maxPaise, string $label = 'Amount'): int
{
    $raw = $in[$key] ?? null;
    if (is_int($raw)) {
        $raw = (string) $raw;
    }
    $text = str_replace([',', '₹', ' '], '', trim((string) $raw));
    if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $text)) {
        throw new TmValidationError($label . ' must be an amount in rupees, like 100 or 99.50.', $key);
    }
    $parts = explode('.', $text);
    $paise = (int) $parts[0] * 100 + (isset($parts[1]) ? (int) str_pad($parts[1], 2, '0') : 0);
    if ($paise < $minPaise || $paise > $maxPaise) {
        throw new TmValidationError($label . ' must be between ' . tm_money($minPaise) . ' and ' . tm_money($maxPaise) . '.', $key);
    }
    return $paise;
}

/* "30" or "30.5" percent -> basis points. */
function tm_v_percent(array $in, string $key, string $label = 'Percentage'): int
{
    $text = trim((string) ($in[$key] ?? ''));
    if (!preg_match('/^\d{1,3}(\.\d{1,2})?$/', $text)) {
        throw new TmValidationError($label . ' must be a number from 0 to 100.', $key);
    }
    $parts = explode('.', $text);
    $bp = (int) $parts[0] * 100 + (isset($parts[1]) ? (int) str_pad($parts[1], 2, '0') : 0);
    if ($bp > 10000) {
        throw new TmValidationError($label . ' must be a number from 0 to 100.', $key);
    }
    return $bp;
}

function tm_valid_upi(string $value): bool
{
    return (bool) preg_match('/^[A-Za-z0-9][A-Za-z0-9.\-_]{1,255}@[A-Za-z][A-Za-z0-9]{1,63}$/', $value);
}

function tm_valid_ifsc(string $value): bool
{
    return (bool) preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $value);
}

function tm_valid_account_number(string $value): bool
{
    return (bool) preg_match('/^\d{9,18}$/', $value);
}

/* UPI transaction reference (UTR): 12 digits. */
function tm_v_utr(array $in, string $key): string
{
    $value = preg_replace('/\s+/', '', (string) ($in[$key] ?? ''));
    if (!preg_match('/^\d{12}$/', $value)) {
        throw new TmValidationError('The UPI transaction ID (UTR) has 12 digits.', $key);
    }
    return $value;
}

/* Bank / UPI payout reference typed by the admin. */
function tm_v_reference(array $in, string $key): string
{
    $value = trim((string) ($in[$key] ?? ''));
    if (!preg_match('/^[A-Za-z0-9\-_\/]{6,40}$/', $value)) {
        throw new TmValidationError('The payment reference (UTR / bank reference) must have 6 to 40 letters or digits.', $key);
    }
    return $value;
}

/* A date "YYYY-MM-DD" (UTC start of that Indian day) or null. */
function tm_v_date(array $in, string $key, bool $required = false): ?string
{
    $raw = trim((string) ($in[$key] ?? ''));
    if ($raw === '') {
        if ($required) {
            throw new TmValidationError('The date is required.', $key);
        }
        return null;
    }
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        throw new TmValidationError('The date must look like 2026-12-31.', $key);
    }
    return gmdate('Y-m-d H:i:s', gmmktime(0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]) - tm_offset_minutes() * 60);
}

/* End (exclusive) of the Indian day that starts at $dayStartUtc. */
function tm_day_end(?string $dayStartUtc): ?string
{
    return $dayStartUtc ? gmdate('Y-m-d H:i:s', strtotime($dayStartUtc . ' UTC') + 86400) : null;
}

/* The same question typed twice into one bank gives the same hash. */
function tm_question_hash(string $text, string $qtype, array $options): string
{
    $norm = function ($s) {
        return trim(preg_replace('/\s+/u', ' ', mb_strtolower((string) $s)));
    };
    return hash('sha256', $qtype . '|' . $norm($text) . '|' . implode('|', array_map($norm, $options)));
}

/* Checks one question (from the form or a CSV row) and returns the clean values. */
function tm_validate_question(array $q): array
{
    $qtype = tm_v_enum($q, 'qtype', ['mcq', 'true_false', 'short_answer'], 'mcq', 'Question type');
    $text = tm_v_text($q, 'question_text', 5, 5000, true, true, 'Question');
    $options = [];
    if ($qtype === 'mcq') {
        $rawOptions = $q['options'] ?? [];
        if (is_string($rawOptions)) {
            $rawOptions = preg_split('/\s*\|\s*|\n/', $rawOptions);
        }
        foreach ((array) $rawOptions as $opt) {
            $opt = trim(preg_replace('/\p{C}/u', '', (string) $opt));
            if ($opt !== '') {
                if (mb_strlen($opt) > 500) {
                    throw new TmValidationError('An option can have at most 500 characters.', 'options');
                }
                $options[] = $opt;
            }
        }
        if (count($options) < 2 || count($options) > 6) {
            throw new TmValidationError('A multiple-choice question needs 2 to 6 options.', 'options');
        }
        if (count(array_unique(array_map('mb_strtolower', $options))) !== count($options)) {
            throw new TmValidationError('Two options are the same.', 'options');
        }
    } elseif ($qtype === 'true_false') {
        $options = ['True', 'False'];
    }
    $answer = tm_v_text($q, 'correct_answer', 1, 500, true, false, 'Correct answer');
    if ($options) {
        // The answer may be the option text or its letter (A, B, …).
        $letter = strtoupper($answer);
        if (strlen($letter) === 1 && ord($letter) >= 65 && ord($letter) < 65 + count($options)) {
            $answer = $options[ord($letter) - 65];
        }
        $match = null;
        foreach ($options as $opt) {
            if (mb_strtolower($opt) === mb_strtolower($answer)) {
                $match = $opt;
            }
        }
        if ($match === null) {
            throw new TmValidationError('The correct answer must be one of the options (or its letter A, B, C …).', 'correct_answer');
        }
        $answer = $match;
    }
    $marksText = trim((string) ($q['marks'] ?? '1'));
    if (!preg_match('/^\d{1,3}(\.\d{1,2})?$/', $marksText) || (float) $marksText <= 0 || (float) $marksText > 100) {
        throw new TmValidationError('Marks must be a number from 0.25 to 100.', 'marks');
    }
    return [
        'qtype' => $qtype,
        'question_text' => $text,
        'options' => $options,
        'correct_answer' => $answer,
        'explanation' => tm_v_text($q, 'explanation', 1, 5000, false, true, 'Explanation'),
        'marks' => number_format((float) $marksText, 2, '.', ''),
        'difficulty' => tm_v_enum($q, 'difficulty', ['easy', 'medium', 'hard'], 'medium', 'Difficulty'),
    ];
}
