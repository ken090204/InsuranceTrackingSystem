<?php
namespace App\Services;

use App\Config\Env;

/**
 * Email notifications via PHP mail() or SMTP-ready headers.
 */
class EmailService
{
    private SupabaseClient $db;

    public function __construct()
    {
        $this->db = new SupabaseClient();
    }

    public function send(string $to, string $subject, string $body, ?string $userId = null): bool
    {
        $from = Env::get('MAIL_FROM_ADDRESS', 'noreply@localhost');
        $fromName = Env::get('MAIL_FROM_NAME', 'Insurance System');
        $headers = [
            'MIME-Version: 1.0',
            'Content-type: text/html; charset=utf-8',
            'From: ' . $fromName . ' <' . $from . '>',
        ];
        $html = '<html><body><h2>' . htmlspecialchars($subject) . '</h2><p>' . nl2br(htmlspecialchars($body)) . '</p></body></html>';
        $sent = @mail($to, $subject, $html, implode("\r\n", $headers));

        if ($userId) {
            $this->db->from('notifications', 'POST', [
                'user_id' => $userId,
                'title' => $subject,
                'message' => $body,
                'delivery_status' => $sent ? 'sent' : 'failed',
            ], null, true);
        }

        if (!$sent) {
            $this->db->from('failed_notifications', 'POST', [
                'recipient_email' => $to,
                'payload' => json_encode(['subject' => $subject, 'body' => $body]),
                'error_reason' => 'mail() returned false',
            ], null, true);
        }

        return $sent;
    }

    public function retryFailed(string $failedId): array
    {
        $res = $this->db->from('failed_notifications', 'GET', null, 'id=eq.' . $failedId, true);
        if (!$res['ok'] || empty($res['data'][0])) {
            return ['success' => false, 'message' => 'Record not found.'];
        }
        $row = $res['data'][0];
        $payload = is_string($row['payload']) ? json_decode($row['payload'], true) : $row['payload'];
        $sent = $this->send(
            $row['recipient_email'],
            $payload['subject'] ?? 'Notification',
            $payload['body'] ?? ''
        );
        if ($sent) {
            $this->db->from('failed_notifications', 'DELETE', null, 'id=eq.' . $failedId, true);
        } else {
            $this->db->from('failed_notifications', 'PATCH', [
                'retry_count' => ((int) ($row['retry_count'] ?? 0)) + 1,
            ], 'id=eq.' . $failedId, true);
        }
        return ['success' => $sent, 'message' => $sent ? 'Email sent.' : 'Retry failed.'];
    }
}
