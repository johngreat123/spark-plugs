<?php

declare(strict_types=1);

require_once __DIR__ . '/../models/AppGuard.php';
require_once __DIR__ . '/../models/Notification.php';
require_once __DIR__ . '/../core/EventBroadcaster.php';
require_once __DIR__ . '/../core/InputPolicy.php';
require_once __DIR__ . '/../access/models/AccessUser.php';
require_once __DIR__ . '/../access/models/ActivityLog.php';
require_once __DIR__ . '/../access/models/Permission.php';

/**
 * The bell in the workflow console (user, 2026-12-03): every signed-in user
 * reads their own notifications; whoever has app_feature:notify_send
 * (Permissions & Roles - admins to start with) sends them, to one user or to
 * everyone. A message reaches an open console at once through the event
 * stream ('user_notification', delivered only to its recipient - see
 * EventStreamController); its text is read from here, never from the stream.
 */
final class NotificationController
{
    public function list(): void
    {
        $user = AppGuard::requireAuth();
        $this->json(['success' => true] + Notification::forUser((int) $user['id']));
    }

    public function markRead(): void
    {
        $user = AppGuard::requireAuth();
        $this->requirePost();
        $input = $this->input();
        $ids = !empty($input['all']) ? [] : array_map('intval', is_array($input['ids'] ?? null) ? $input['ids'] : []);
        if (empty($input['all']) && $ids === []) {
            $this->json(['success' => false, 'message' => 'Nothing to mark as read.'], 400);
        }
        Notification::markRead((int) $user['id'], $ids);
        $this->json(['success' => true, 'unread' => Notification::forUser((int) $user['id'], 1)['unread']]);
    }

    /** Who a message can go to: every active account this sender may see. */
    public function recipients(): void
    {
        $user = $this->requireSender();
        $this->json(['success' => true, 'users' => self::recipientsFor($user)]);
    }

    public function send(): void
    {
        $user = $this->requireSender();
        $this->requirePost();
        [$status, $answer] = self::deliver($user, $this->input());
        $this->json($answer, $status);
    }

    /**
     * Who a message can go to: every active account but the sender;
     * developer accounts only for a developer.
     *
     * @param array<string, mixed> $user
     * @return list<array{id: int, username: string, fullname: string}>
     */
    public static function recipientsFor(array $user): array
    {
        $isDev = (string) $user['role'] === 'developer';
        $list = array_values(array_filter(
            AccessUser::all($isDev),
            static fn (array $u): bool => ($u['status'] ?? 'active') !== 'blocked' && (int) $u['id'] !== (int) $user['id']
        ));
        return array_map(static fn (array $u): array => [
            'id' => (int) $u['id'], 'username' => (string) $u['username'], 'fullname' => (string) ($u['fullname'] ?? ''),
        ], $list);
    }

    /**
     * Checks and sends one message for $user - the bell's Send tab and the
     * admin console's Notifications page both come here, so both follow the
     * same rules, log the same way and reach consoles the same way.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $input to ('all' | 'user'), recipient_id, title, body
     * @return array{0: int, 1: array<string, mixed>} HTTP status, answer
     */
    public static function deliver(array $user, array $input): array
    {
        $to = (string) ($input['to'] ?? '');
        $title = trim((string) ($input['title'] ?? ''));
        $body = trim((string) ($input['body'] ?? ''));

        if ($title === '' || $body === '') {
            return [400, ['success' => false, 'message' => 'Enter a title and a message.']];
        }
        if (mb_strlen($title) > Notification::TITLE_MAX || mb_strlen($body) > Notification::BODY_MAX) {
            return [400, ['success' => false, 'message' => 'The title is at most ' . Notification::TITLE_MAX . ' characters and the message ' . Notification::BODY_MAX . '.']];
        }

        $recipient = null;
        if ($to === 'user') {
            $rid = (int) ($input['recipient_id'] ?? 0);
            $target = $rid > 0 ? AccessUser::find($rid) : null;
            $isDev = (string) $user['role'] === 'developer';
            if ($target === null || (int) $target['id'] === (int) $user['id']
                || (!$isDev && (string) $target['role'] === 'developer') || ($target['status'] ?? 'active') === 'blocked') {
                return [400, ['success' => false, 'message' => 'Choose a user to send it to.']];
            }
            $recipient = $target;
        } elseif ($to !== 'all') {
            return [400, ['success' => false, 'message' => 'Choose who it goes to: everyone or one user.']];
        }

        $id = Notification::send((int) $user['id'], (string) $user['username'], $recipient === null ? null : (int) $recipient['id'], $title, $body);
        ActivityLog::record('notification_sent', '5_priv_notifications', (string) $id, [
            'to' => $recipient === null ? 'everyone' : (string) $recipient['username'], 'title' => $title,
        ]);
        self::announce($id, $recipient === null ? null : (int) $recipient['id'], (string) $user['username']);

        return [200, [
            'success' => true,
            'id' => $id,
            'message' => $recipient === null ? 'Sent to everyone.' : 'Sent to ' . $recipient['username'] . '.',
        ]];
    }

    public function sent(): void
    {
        $user = $this->requireSender();
        $audience = (string) ($_GET['audience'] ?? '');
        $audience = in_array($audience, ['all', 'user'], true) ? $audience : '';
        $this->json(['success' => true, 'items' => Notification::sentBy((int) $user['id'], 30, $audience)]);
    }

    /**
     * Tells open consoles that a notification is waiting - only its id and
     * who it is for; each console reads the text from list().
     */
    public static function announce(int $id, ?int $recipientId, string $from): void
    {
        EventBroadcaster::publish('user_notification', 'New notification', '', [
            'notification_id' => $id, 'recipient_id' => $recipientId, 'actor' => $from,
        ]);
    }

    /** @return array<string, mixed> */
    private function requireSender(): array
    {
        $user = AppGuard::requireAuth();
        if (!Permission::can((string) $user['role'], 'app_feature:notify_send', (int) $user['id'])) {
            $this->json(['success' => false, 'message' => 'Sending notifications is not allowed for your account.'], 403);
        }
        return $user;
    }

    private function requirePost(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->json(['success' => false, 'message' => 'Method not allowed.'], 405);
        }
    }

    /** @return array<string, mixed> */
    private function input(): array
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
