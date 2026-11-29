<?php
// Logs a session out when the account's password was changed after that session started.
//
// How it works:
//   - When someone logs in, we save a short fingerprint of their current password hash in the session.
//   - On every page, bootstrap.php compares it with the password in the database.
//   - A password change (reset or profile) makes the old fingerprint stop matching, so every OTHER
//     browser that is still logged in is logged out on its next click.
// Nothing new is stored in the database.

// A short fingerprint of the password hash (the hash itself is never copied into the session).
function password_stamp(string $passwordHash): string
{
    return substr(hash('sha256', $passwordHash), 0, 32);
}

// Saves the fingerprint of the CURRENT password in this session.
// Call it after a login or sign-up, and after a user changes their own password.
function session_stamp_save(PDO $pdo, int $memberId): void
{
    $st = $pdo->prepare('SELECT Password FROM member WHERE MemberID = ?');
    $st->execute([$memberId]);
    $hash = $st->fetchColumn();

    if ($hash !== false) {
        $_SESSION['pw_stamp'] = password_stamp((string) $hash);
    }
}

// Ends the session on this browser.
function session_stamp_logout(): void
{
    $_SESSION = [];
    session_regenerate_id(true);
}

// Runs on every page (from bootstrap.php). Logs out a session that is no longer valid.
function session_stamp_check(PDO $pdo): void
{
    if (empty($_SESSION['user_id'])) {
        return;   // not logged in
    }

    try {
        $st = $pdo->prepare('SELECT Password FROM member WHERE MemberID = ?');
        $st->execute([(int) $_SESSION['user_id']]);
        $hash = $st->fetchColumn();

        if ($hash === false) {
            session_stamp_logout();                  // the account no longer exists
        } elseif (!isset($_SESSION['pw_stamp'])) {
            $_SESSION['pw_stamp'] = password_stamp((string) $hash);   // a session that started before this check existed
        } elseif (!hash_equals((string) $_SESSION['pw_stamp'], password_stamp((string) $hash))) {
            session_stamp_logout();                  // the password changed after this session started
        }
    } catch (Throwable $ex) {
        error_log('Session check failed: ' . $ex->getMessage());   // a database problem must not log everyone out
    }
}