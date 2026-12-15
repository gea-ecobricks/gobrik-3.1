<?php
/* =========================================================
   GUEST REGISTRATION RETENTION — run daily from cron (CLI only)
   ---------------------------------------------------------
   Example crontab line:
     15 3 * * * php /path/to/gobrik/processes/purge_guest_registrations.php >> /var/log/gobrik-guest-purge.log 2>&1

   1. Deletes guest registrations never confirmed by email after 7 days.
   2. For guests not linked to a Buwana account whose most recent
      training was more than 3 months ago:
        - guests with no registrations left are deleted outright;
        - otherwise their name and email are overwritten and the
          registrations keep only an anonymous row, so course
          attendance numbers stay correct.
   3. Clears the rate-limit IP hash from registrations older than a day.

   Pass --dry-run to print what would happen without changing anything.
========================================================= */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$dry_run = in_array('--dry-run', $argv, true);

require_once __DIR__ . '/../gobrikconn_env.php';

function logLine(string $msg): void {
    echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
}

$gobrik_conn->set_charset('utf8mb4');

/* ---------- 1. Unconfirmed guest registrations older than 7 days ---------- */

$sql_unverified_where = "status = 'unverified' AND buwana_id IS NULL AND guest_id IS NOT NULL
                         AND created_at < (NOW() - INTERVAL 7 DAY)";

$res = $gobrik_conn->query("SELECT COUNT(*) AS n FROM training_registrations_tb WHERE $sql_unverified_where");
$unverified_count = (int)$res->fetch_assoc()['n'];
logLine("Unconfirmed guest registrations older than 7 days: $unverified_count");

if (!$dry_run && $unverified_count > 0) {
    $gobrik_conn->query("DELETE FROM training_registrations_tb WHERE $sql_unverified_where");
    logLine("Deleted {$gobrik_conn->affected_rows} unconfirmed registrations");
}

/* ---------- 2. Guests past the 3-month retention period ---------- */

$sql_due = "SELECT g.guest_id, COUNT(r.registration_id) AS reg_count
            FROM guest_registrants_tb g
            LEFT JOIN training_registrations_tb r ON r.guest_id = g.guest_id
            LEFT JOIN tb_trainings t ON t.training_id = r.training_id
            WHERE g.purged_at IS NULL
              AND g.buwana_id IS NULL
              AND g.created_at < (NOW() - INTERVAL 7 DAY)
            GROUP BY g.guest_id
            HAVING reg_count = 0
                OR MAX(COALESCE(t.training_date, r.created_at)) < (NOW() - INTERVAL 3 MONTH)";

$res = $gobrik_conn->query($sql_due);
$delete_ids = [];
$anonymize_ids = [];
while ($row = $res->fetch_assoc()) {
    if ((int)$row['reg_count'] === 0) {
        $delete_ids[] = (int)$row['guest_id'];
    } else {
        $anonymize_ids[] = (int)$row['guest_id'];
    }
}
logLine('Guests to delete (no registrations): ' . count($delete_ids));
logLine('Guests to anonymise (last training > 3 months ago): ' . count($anonymize_ids));

if (!$dry_run) {
    $stmt_delete = $gobrik_conn->prepare(
        "DELETE FROM guest_registrants_tb WHERE guest_id = ? AND buwana_id IS NULL"
    );
    foreach ($delete_ids as $guest_id) {
        $stmt_delete->bind_param('i', $guest_id);
        $stmt_delete->execute();
    }
    $stmt_delete->close();

    $stmt_guest = $gobrik_conn->prepare(
        "UPDATE guest_registrants_tb
         SET email = CONCAT('purged-', guest_id, '@invalid.local'),
             full_name = 'Removed guest', first_name = 'Guest', purged_at = NOW()
         WHERE guest_id = ? AND buwana_id IS NULL"
    );
    $stmt_regs = $gobrik_conn->prepare(
        "UPDATE training_registrations_tb
         SET attendee_name = NULL, attendee_email = NULL,
             access_token_hash = NULL, access_token_expires = NULL, created_ip_hash = NULL
         WHERE guest_id = ? AND buwana_id IS NULL"
    );
    foreach ($anonymize_ids as $guest_id) {
        $gobrik_conn->begin_transaction();
        try {
            $stmt_guest->bind_param('i', $guest_id);
            $stmt_guest->execute();
            $stmt_regs->bind_param('i', $guest_id);
            $stmt_regs->execute();
            $gobrik_conn->commit();
        } catch (Throwable $e) {
            $gobrik_conn->rollback();
            logLine("Failed to anonymise guest $guest_id: " . $e->getMessage());
        }
    }
    $stmt_guest->close();
    $stmt_regs->close();
}

/* ---------- 3. Drop IP hashes once the rate-limit window has passed ---------- */

if (!$dry_run) {
    $gobrik_conn->query(
        "UPDATE training_registrations_tb SET created_ip_hash = NULL
         WHERE created_ip_hash IS NOT NULL AND created_at < (NOW() - INTERVAL 1 DAY)"
    );
    logLine("Cleared {$gobrik_conn->affected_rows} IP hashes");
}

logLine($dry_run ? 'Dry run complete, nothing changed.' : 'Done.');
$gobrik_conn->close();
