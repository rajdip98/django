<?php
/*
 * One-time website installer for shared hosting (cPanel / LiteSpeed).
 *
 * 1. Upload website_public_html.zip and this file (unzip-site.php) into public_html.
 * 2. Open https://<your-domain>/unzip-site.php in the browser.
 * 3. It checks that the zip arrived whole, then "Install the website" extracts it into
 *    public_html (replacing the old files; uploaded pictures, files and messages stay), and
 *    deletes the zip and itself.
 * 4. Files of another program found in the website's own folders (assets/, assets/pdfjs/) are moved to the
 *    private folder (contact-messages/removed-from-website/), not deleted: an app unpacked into assets/ brings
 *    its own .htaccess and index.html, which answer for the style sheet and the scripts, so every page would
 *    load without them. The last page then checks, in the browser, that they really arrive.
 *
 * It only works for 2 hours after it was uploaded, so a copy left behind by mistake does nothing.
 */
const ZIP_NAME = 'website_public_html.zip';
const USABLE_SECONDS = 2 * 3600;

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

function h($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

function page($title, $body, $ok = true) {
    $color = $ok ? '#1f7a3d' : '#b00020';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">',
         '<meta name="robots" content="noindex"><title>', h($title), '</title>',
         '<style>body{font-family:system-ui,Segoe UI,Arial,sans-serif;background:#f3f5fb;color:#1b1f3b;margin:0;padding:24px}',
         'main{max-width:640px;margin:40px auto;background:#fff;border-radius:14px;padding:28px;box-shadow:0 8px 30px rgba(30,40,90,.08)}',
         'h1{font-size:1.5rem;margin:0 0 12px;color:', $color, '}li{margin:6px 0}',
         'button,.btn{display:inline-block;background:#3b3fd8;color:#fff;border:0;border-radius:10px;padding:12px 20px;font-size:1rem;font-weight:600;cursor:pointer;text-decoration:none}',
         'code{background:#eef0fb;padding:2px 6px;border-radius:6px}.warn{background:#fff4e0;border-left:4px solid #e08a00;padding:10px 14px;border-radius:8px}',
         '.good{background:#e8f6ec;border-left:4px solid #1f7a3d;padding:10px 14px;border-radius:8px}</style></head><body><main><h1>', h($title), '</h1>', $body, '</main></body></html>';
    exit;
}

/* The files and folders in the website's own folders (those in the zip, like assets/) that are not in the zip. */
function foreign_files($dir, $names) {
    $own = [];
    foreach (array_keys($names) as $name) {
        for ($d = dirname($name); $d !== '.' && $d !== '' && $d !== '/'; $d = dirname($d)) {
            $own[$d] = true;
        }
    }
    $found = [];
    foreach (array_keys($own) as $folder) {
        foreach (@scandir($dir . '/' . $folder) ?: [] as $entry) {
            $rel = $folder . '/' . $entry;
            if ($entry !== '.' && $entry !== '..' && !isset($names[$rel]) && !isset($own[$rel])) {
                $found[] = $rel;
            }
        }
    }
    sort($found);
    return $found;
}

/* The website's private folder (as contact_storage_dir() in the website finds it): next to public_html, or in it. */
function private_dir($dir) {
    foreach ([dirname($dir) . '/contact-messages', $dir . '/contact-messages'] as $p) {
        if (!is_dir($p)) {
            @mkdir($p, 0700, true);
        }
        if (is_dir($p) && is_writable($p)) {
            if (!file_exists($p . '/.htaccess')) {
                @file_put_contents($p . '/.htaccess', "Require all denied\nDeny from all\n");
            }
            return $p;
        }
    }
    return null;
}

/* Moves those files into the private folder. Returns [moved, where, could not move]. */
function move_foreign_files($dir, $found) {
    $private = private_dir($dir);
    $target = $private ? $private . '/removed-from-website/' . date('Y-m-d_His') : '';
    $moved = [];
    $failed = [];
    foreach ($found as $rel) {
        $dest = $target . '/' . $rel;
        if ($target !== '' && (is_dir(dirname($dest)) || @mkdir(dirname($dest), 0700, true)) && @rename($dir . '/' . $rel, $dest)) {
            $moved[] = $rel;
        } else {
            $failed[] = $rel;
        }
    }
    $where = $target === '' ? '' : (basename(dirname($private)) === basename($dir) ? basename($dir) . '/' : '') .
             'contact-messages/removed-from-website/' . basename($target);
    return [$moved, $where, $failed];
}

function file_list($files) {
    return '<ul>' . implode('', array_map(function ($f) { return '<li><code>' . h($f) . '</code></li>'; }, array_slice($files, 0, 30))) .
           (count($files) > 30 ? '<li>… and ' . (count($files) - 30) . ' more</li>' : '') . '</ul>';
}

$dir = __DIR__;
$zipPath = $dir . '/' . ZIP_NAME;
$self = __FILE__;

if (time() - (int) @filemtime($self) > USABLE_SECONDS) {
    @unlink($self);
    page('This installer has expired', '<p>It only works for 2 hours after it is uploaded, and it has now deleted itself. ' .
         'Upload <code>unzip-site.php</code> again if you still need it.</p>', false);
}
if (!class_exists('ZipArchive')) {
    page('The hosting cannot open zip files from PHP', '<p>Please extract <code>' . h(ZIP_NAME) . '</code> in cPanel instead: ' .
         'File Manager → public_html → right-click the zip → <b>Extract</b> → extract into <code>/public_html</code>.</p>', false);
}
if (!is_file($zipPath)) {
    page('The zip file is not here yet', '<p>Upload <code>' . h(ZIP_NAME) . '</code> into the same folder as this file ' .
         '(<code>' . h($dir) . '</code>), wait until the upload shows 100%, then reload this page.</p>', false);
}

// Check the zip before touching anything.
$zip = new ZipArchive();
$opened = $zip->open($zipPath, defined('ZipArchive::CHECKCONS') ? ZipArchive::CHECKCONS : 0);
$size = (int) filesize($zipPath);
$sizeText = number_format($size / 1048576, 2) . ' MB (' . number_format($size) . ' bytes)';
if ($opened !== true) {
    page('The zip file is damaged or only partly uploaded', '<p>Its size here is ' . h($sizeText) . '. The upload was probably cut off.</p>' .
         '<ol><li>Delete <code>' . h(ZIP_NAME) . '</code> in cPanel → File Manager.</li><li>Upload it again and wait until it shows 100%.</li>' .
         '<li>Reload this page.</li></ol>', false);
}
$names = [];
for ($i = 0; $i < $zip->numFiles; $i++) {
    $name = (string) $zip->getNameIndex($i);
    if ($name === '' || $name[0] === '/' || $name[0] === '\\' || preg_match('#(^|[/\\\\])\.\.([/\\\\]|$)#', $name) || strpos($name, ':') !== false) {
        page('This zip has a file with an unsafe path', '<p>' . h($name) . '</p><p>Nothing was changed.</p>', false);
    }
    $names[$name] = true;
}
$needed = ['index.html', 'admin.php', 'site-db.php', 'assets/site.js', '.htaccess'];
$missing = array_values(array_filter($needed, function ($n) use ($names) { return !isset($names[$n]); }));
if ($missing) {
    page('This is not the website zip', '<p>It does not contain ' . h(implode(', ', $missing)) . '. Upload <code>' . h(ZIP_NAME) .
         '</code> (not the cPanel package) and reload this page.</p>', false);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    $foreign = foreign_files($dir, $names);
    page('Ready to install the website',
         '<p>The zip arrived whole: ' . h($sizeText) . ', ' . number_format($zip->numFiles) . ' files.</p>' .
         '<p>Installing puts the new website files into <code>' . h($dir) . '</code>, replacing the old ones. ' .
         'Your students, exams, results, orders, uploaded pictures and files stay as they are.</p>' .
         ($foreign ? '<p class="warn"><b>Files of another program are in the website\'s own folder.</b> They stop the style, ' .
                     'scripts and pictures from loading, so installing moves them into the private folder ' .
                     '<code>contact-messages/removed-from-website/</code> (nothing is deleted):</p>' . file_list($foreign) : '') .
         '<form method="post"><button type="submit">Install the website</button></form>');
}

// Install: extract every file, then check the important ones are in place.
@set_time_limit(300);
if (!$zip->extractTo($dir)) {
    page('Some files could not be written', '<p>The hosting refused to write some files in <code>' . h($dir) . '</code>. ' .
         'Extract the zip in cPanel → File Manager instead (right-click → Extract).</p>', false);
}
$zip->close();
clearstatcache();
$notThere = array_values(array_filter($needed, function ($n) use ($dir) { return !is_file($dir . '/' . $n); }));
if ($notThere) {
    page('The website was only partly installed', '<p>These files are missing: ' . h(implode(', ', $notThere)) .
         '. Extract the zip in cPanel → File Manager instead.</p>', false);
}
list($moved, $where, $failed) = move_foreign_files($dir, foreign_files($dir, $names));
@unlink($zipPath);
@unlink($self);
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
$home = ($https ? 'https://' : 'http://') . preg_replace('/[^A-Za-z0-9.:\-]/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')) .
        rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';
// In the browser: do the style sheet, the script and a picture arrive as themselves (not as some other page)?
$assetsCheck = '<p id="assets-check">Checking that the style, scripts and pictures load…</p><script>' .
    '(function(){var want={"assets/style.css":"text/css","assets/site.js":"javascript","assets/login-study.svg":"image/svg"},' .
    'box=document.getElementById("assets-check"),bad=[],left=0;' .
    'function done(){if(--left)return;box.className=bad.length?"warn":"good";box.innerHTML=bad.length?' .
    '"<b>The style, scripts or pictures do not load yet:</b> "+bad.join("; ")+". Something else on the hosting still answers for ' .
    '<code>/assets/</code>. In cPanel → File Manager (Settings → Show Hidden Files) open <code>public_html/assets</code> and ' .
    'delete every file and folder that is not the website\'s (a <code>.htaccess</code>, an <code>index.html</code>, an inner ' .
    '<code>assets</code> folder), then upload the website zip again.":"✅ The style, scripts and pictures load correctly.";}' .
    'Object.keys(want).forEach(function(f){left++;fetch(f+"?check="+Date.now(),{cache:"no-store"}).then(function(r){' .
    'var t=r.headers.get("content-type")||"";if(!r.ok||t.indexOf(want[f])<0)bad.push(f+" arrives as "+(t||"nothing")+" ("+r.status+")");})' .
    '.catch(function(){bad.push(f+" does not arrive");}).then(done);});})();</script>';
page('The website is installed', '<p>All files are in place, and the zip and this installer have been deleted.</p>' .
     ($moved ? '<p class="warn"><b>' . count($moved) . ' file(s) of another program were moved out of the website\'s folder</b> ' .
               '(they stopped the style, scripts and pictures from loading). They are kept in <code>' . h($where) . '</code>:</p>' . file_list($moved) : '') .
     ($failed ? '<p class="warn"><b>These files of another program could not be moved.</b> Delete them in cPanel → File Manager ' .
                '(Settings → Show Hidden Files):</p>' . file_list($failed) : '') .
     $assetsCheck .
     '<p>The database updates itself on the first visit.</p><p><a class="btn" href="' . h($home) . '">Open the website</a></p>');
