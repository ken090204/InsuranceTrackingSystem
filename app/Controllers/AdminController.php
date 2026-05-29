<?php
namespace App\Controllers;

use App\Helpers\Response;
use App\Helpers\Security;
use App\Middleware\AuthMiddleware;
use App\Services\AuthService;
use App\Services\EmailService;
use App\Services\LogService;
use App\Services\SupabaseClient;

class AdminController
{
    private SupabaseClient $db;
    private AuthService $auth;
    private LogService $logs;

    public function __construct()
    {
        $this->db = new SupabaseClient();
        $this->auth = new AuthService();
        $this->logs = new LogService();
    }

    public function stats(): void
    {
        AuthMiddleware::requireAuth('admin');

        $students = $this->db->from('users', 'GET', null, 'select=id&role=eq.student&is_deleted=eq.false', true);
        $beneficiaries = $this->db->from('beneficiaries', 'GET', null, 'select=status,user_id&is_deleted=eq.false', true);

        $totalStudents = is_array($students['data']) ? count($students['data']) : 0;
        $updated = 0;
        $notUpdated = 0;

        if (!empty($beneficiaries['data'])) {
            foreach ($beneficiaries['data'] as $b) {
                if (($b['status'] ?? '') === 'Updated') {
                    $updated++;
                } else {
                    $notUpdated++;
                }
            }
        }

        // Students without any beneficiary row count as not updated
        $withoutRecord = max(0, $totalStudents - ($updated + $notUpdated));
        $notUpdated += $withoutRecord;

        Response::success([
            'total_students' => $totalStudents,
            'updated_records' => $updated,
            'not_updated_records' => $notUpdated,
        ]);
    }

    public function students(): void
    {
        AuthMiddleware::requireAuth('admin');

        $page = max(1, (int) ($_GET['page'] ?? 1));
        $limit = min(50, max(5, (int) ($_GET['limit'] ?? 10)));
        $offset = ($page - 1) * $limit;
        $search = trim($_GET['search'] ?? '');
        $statusFilter = $_GET['status'] ?? '';

        $query = 'select=id,student_id,fullname,email,username,created_at,beneficiaries(status,updated_at,fullname,relationship,contact_number,address)&role=eq.student&is_deleted=eq.false&order=fullname.asc&limit=' . $limit . '&offset=' . $offset;

        if ($search !== '') {
            $s = rawurlencode('%' . $search . '%');
            $query .= '&or=(fullname.ilike.' . $s . ',email.ilike.' . $s . ',student_id.ilike.' . $s . ',username.ilike.' . $s . ')';
        }

        $res = $this->db->from('users', 'GET', null, $query, true);
        $rows = $res['data'] ?? [];

        if ($statusFilter === 'Updated' || $statusFilter === 'Not Updated') {
            $rows = array_values(array_filter($rows, function ($row) use ($statusFilter) {
                $ben = $row['beneficiaries'][0] ?? null;
                $status = $ben['status'] ?? 'Not Updated';
                return $status === $statusFilter;
            }));
        }

        Response::success([
            'students' => $rows,
            'page' => $page,
            'limit' => $limit,
        ]);
    }

    public function notifications(): void
    {
        AuthMiddleware::requireAuth('admin');
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $limit = min(50, max(5, (int) ($_GET['limit'] ?? 20)));
        $offset = ($page - 1) * $limit;

        $res = $this->db->from(
            'notifications',
            'GET',
            null,
            'select=*,users(fullname,email)&order=created_at.desc&limit=' . $limit . '&offset=' . $offset,
            true
        );
        Response::success(['notifications' => $res['data'] ?? []]);
    }

    public function failedNotifications(): void
    {
        AuthMiddleware::requireAuth('admin');
        $res = $this->db->from('failed_notifications', 'GET', null, 'select=*&order=created_at.desc&limit=50', true);
        Response::success(['failed' => $res['data'] ?? []]);
    }

    public function retryNotification(): void
    {
        $admin = AuthMiddleware::requireAuth('admin');
        $body = Security::jsonBody();
        $id = $body['id'] ?? '';
        if (!$id) {
            Response::error('Notification id required.');
        }
        $email = new EmailService();
        $result = $email->retryFailed($id);
        $this->logs->recordActivity($admin['id'], 'Retried failed notification ' . $id);
        if (!$result['success']) {
            Response::error($result['message'], 500);
        }
        Response::success(null, $result['message']);
    }

    public function loginHistory(): void
    {
        AuthMiddleware::requireAuth('admin');
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $res = $this->logs->getLoginHistory($page);
        Response::success(['history' => $res['data'] ?? []]);
    }

    public function activityLogs(): void
    {
        AuthMiddleware::requireAuth('admin');
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $res = $this->logs->getActivityLogs($page);
        Response::success(['logs' => $res['data'] ?? []]);
    }
}
