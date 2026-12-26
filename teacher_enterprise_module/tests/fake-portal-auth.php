<?php
/*
 * Test callback for the 'callback' adapter: the kind of small file a site
 * owner writes (see docs/INTEGRATION.md). It reads the stand-in portal's
 * session written by tests/fake-portal.php.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);
    exit;
}

function test_portal_current_user(): ?array
{
    $user = $_SESSION['portal_user'] ?? null;
    return is_array($user) ? $user : null;
}
