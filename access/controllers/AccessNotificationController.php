<?php

declare(strict_types=1);

require_once __DIR__ . '/../models/AccessGuard.php';
require_once __DIR__ . '/../models/AccessCsrf.php';
require_once __DIR__ . '/../models/Permission.php';
require_once __DIR__ . '/../../models/Notification.php';
require_once __DIR__ . '/../../controllers/NotificationController.php';

/**
 * The admin console's Notifications page (user, 2026-12-03: "the admin
 * console - the send message - so admin can send a message to a specific
 * user or to all"). Send to everyone or one user, and the Sent log of every
 * message sent from either console, filtered by who it went to.
 *
 * Gated by the same permission as the bell's Send tab,
 * app_feature:notify_send (Permissions & Roles, "Account & notifications"),
 * so whoever may send from one console may send from the other. Sending goes
 * through NotificationController::deliver(): same checks, same log entry,
 * same live delivery.
 */
final class AccessNotificationController
{
    /** The tab key the admin console shows this page under (not a permission row). */
    public const TAB = 'notifications';
    public const PERMISSION = 'app_feature:notify_send';

    public static function allowed(array $user): bool
    {
        return Permission::can((string) ($user['role'] ?? ''), self::PERMISSION, isset($user['id']) ? (int) $user['id'] : null);
    }

    /** GET ?audience=all|user|'' - every message sent, newest first. */
    public function list(): void
    {
        $user = $this->requireSender();
        $audience = (string) ($_GET['audience'] ?? '');
        $audience = in_array($audience, ['all', 'user'], true) ? $audience : '';
        $mine = !empty($_GET['mine']);
        $this->json(['success' => true, 'items' => Notification::sent($mine ? (int) $user['id'] : null, $audience, 200)]);
    }

    public function recipients(): void
    {
        $user = $this->requireSender();
        $this->json(['success' => true, 'users' => NotificationController::recipientsFor($user)]);
    }

    public function send(): void
    {
        $user = $this->requireSender();
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->json(['success' => false, 'message' => 'Method not allowed.'], 405);
        }
        $input = $this->readInput();
        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }
        [$status, $answer] = NotificationController::deliver($user, $input);
        $this->json($answer, $status);
    }

    /** @return array<string, mixed> */
    private function requireSender(): array
    {
        $user = AccessGuard::requireApiAuth();
        if (!self::allowed($user)) {
            $this->json(['success' => false, 'message' => 'Sending notifications is not allowed for your account.'], 403);
        }
        return $user;
    }

    /** @return array<string, mixed> */
    private function readInput(): array
    {
        $decoded = json_decode((string) file_get_contents('php://input'), true);
        return is_array($decoded) ? $decoded : $_POST;
    }

    private function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data);
        exit;
    }
}
