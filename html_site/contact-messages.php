<?php
/* The messages sent with the contact form. Needs the password from contact-settings.php. */

require __DIR__ . '/contact-storage.php';

header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Robots-Tag: noindex');
header('Content-Type: text/html; charset=utf-8');

function h($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }

$settings = contact_settings();
$hasPassword = contact_password_set($settings);
$given = (string) ($_POST['password'] ?? '');
$ok = $hasPassword && contact_password_ok($settings, $given);
if ($given !== '' && !$ok) {
    sleep(2); // slows down guessing
}
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Contact messages</title>
<link rel="stylesheet" href="assets/style.css">
<style>
  .msgs { width: 100%; border-collapse: collapse; font-size: .95rem; }
  .msgs th, .msgs td { border-bottom: 1px solid #e3e6f0; padding: 10px 8px; text-align: left; vertical-align: top; }
  .msgs td.text { white-space: pre-wrap; min-width: 240px; }
</style>
</head>
<body>
<main class="section"><div class="container">
<h1>Contact messages</h1>
<?php if (!$hasPassword): ?>
  <p class="notice notice-info">To read the messages here, add a password to <code>contact-settings.php</code>
    (<code>"password" =&gt; "…"</code>). The messages are also saved in <code>contact-messages/messages.csv</code>
    next to <code>public_html</code> (cPanel → File Manager).</p>
<?php elseif (!$ok): ?>
  <form method="post" class="card" style="max-width:420px">
    <?php if ($given !== ''): ?><p class="notice notice-info">Wrong password.</p><?php endif; ?>
    <label for="password">Password</label>
    <input type="password" id="password" name="password" required autofocus autocomplete="current-password">
    <p><button class="btn btn-primary" type="submit">Show messages</button></p>
  </form>
<?php else:
    $dir = contact_storage_dir();
    $rows = [];
    if ($dir && is_file($dir . '/messages.csv') && ($fh = fopen($dir . '/messages.csv', 'r'))) {
        fgetcsv($fh);
        while (($row = fgetcsv($fh)) !== false) {
            $rows[] = $row;
        }
        fclose($fh);
    }
    $rows = array_reverse($rows); ?>
  <p class="muted"><?= count($rows) ?> message(s), newest first. Click an email address to reply.</p>
  <div style="overflow-x:auto"><table class="msgs">
    <tr><th>Date</th><th>Name</th><th>Email / phone</th><th>Topic</th><th>Message</th></tr>
    <?php foreach ($rows as $r): $r = array_pad($r, 6, ''); $r = array_map(function ($v) { return ltrim($v, "'") === $v ? $v : substr($v, 1); }, $r); ?>
      <tr>
        <td><?= h($r[0]) ?></td>
        <td><?= h($r[1]) ?></td>
        <td><a href="mailto:<?= h(rawurlencode($r[2])) ?>?subject=<?= h(rawurlencode('Re: ' . $r[4])) ?>"><?= h($r[2]) ?></a><br><?= h($r[3]) ?></td>
        <td><?= h($r[4]) ?></td>
        <td class="text"><?= h($r[5]) ?></td>
      </tr>
    <?php endforeach; ?>
  </table></div>
<?php endif; ?>
</div></main>
</body>
</html>
