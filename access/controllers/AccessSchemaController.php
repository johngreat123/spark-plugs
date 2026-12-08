<?php

declare(strict_types=1);

require_once __DIR__ . '/../models/AccessGuard.php';
require_once __DIR__ . '/../models/AccessCsrf.php';
require_once __DIR__ . '/../models/SchemaHealthCheck.php';

/**
 * Manual "Run Schema Check" trigger — the boot-time check in
 * AccessController is throttled to once an hour, so this exists for
 * checking right after a migration/import instead of waiting.
 */
final class AccessSchemaController
{
    public function run(): void
    {
        // Reuses the 'backup' tab's gate: both are admin/developer
        // maintenance actions, not day-to-day data entry, and this way no
        // new permission rows are needed for the check to be reachable.
        AccessGuard::requireTab('backup');

        // A state-changing action (it writes to the activity log) reachable
        // by GET, with SameSite=Lax cookies, is a CSRF opening — a
        // cross-site top-level navigation still carries the session cookie
        // under Lax. Every other mutating admin-console endpoint requires
        // this same token; this one is no longer the exception.
        $input = $this->readInput();
        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }

        $issues = SchemaHealthCheck::runAndLog();

        $this->json(['success' => true, 'issues' => $issues, 'count' => count($issues)]);
    }

    /** @return array<string, mixed> */
    private function readInput(): array
    {
        $raw = file_get_contents('php://input');
        if (!empty($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return $_POST;
    }

    private function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data);
        exit;
    }
}
