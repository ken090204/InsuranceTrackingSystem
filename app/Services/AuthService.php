<?php
namespace App\Services;

use App\Config\Env;
use App\Helpers\Security;

/**
 * Authentication: Supabase Auth + profile in public.users + PHP session.
 */
class AuthService
{
    private SupabaseClient $db;
    private LogService $logs;

    public function __construct()
    {
        $this->db = new SupabaseClient();
        $this->logs = new LogService();
    }

    public function register(array $data): array
    {
        $email = Security::sanitizeEmail($data['email']);
        $username = Security::sanitizeString($data['username']);
        $role = $data['role'] === 'admin' ? 'admin' : 'student';

        // Check duplicate email/username via service role
        $existing = $this->db->from(
            'users',
            'GET',
            null,
            'select=id&or=(email.eq.' . rawurlencode($email) . ',username.eq.' . rawurlencode($username) . ')&is_deleted=eq.false',
            true
        );
        if ($existing['ok'] && !empty($existing['data'])) {
            return ['success' => false, 'message' => 'Email or username already exists.'];
        }

        $signup = $this->db->authSignup([
            'email' => $email,
            'password' => $data['password'],
            'data' => [
                'fullname' => $data['fullname'],
                'student_id' => $data['student_id'],
                'username' => $username,
                'role' => $role,
            ],
        ]);

        if (!$signup['ok']) {
            $msg = is_string($signup['error']) ? $signup['error'] : 'Registration failed.';
            if (str_contains(strtolower($msg), 'already')) {
                $msg = 'Email already registered.';
            }
            return ['success' => false, 'message' => $msg];
        }

        $userId = $signup['data']['id'] ?? ($signup['data']['user']['id'] ?? null);
        if ($userId) {
            // Upsert profile (trigger may have inserted; ensure fields)
            $this->db->from('users', 'PATCH', [
                'student_id' => $data['student_id'],
                'fullname' => $data['fullname'],
                'email' => $email,
                'username' => $username,
                'role' => $role,
                'is_deleted' => false,
            ], 'id=eq.' . $userId, true);
        }

        return ['success' => true, 'message' => 'Registration successful. Please sign in.'];
    }

    public function login(string $identifier, string $password): array
    {
        $identifier = trim($identifier);
        $maxAttempts = Env::getInt('LOGIN_MAX_ATTEMPTS', 5);
        $lockMinutes = Env::getInt('LOGIN_LOCKOUT_MINUTES', 15);

        // Resolve email from username if needed
        $profile = $this->resolveProfile($identifier);
        $email = $profile['email'] ?? (filter_var($identifier, FILTER_VALIDATE_EMAIL) ? $identifier : null);

        if (!$email) {
            $this->logs->recordLogin(null, $identifier, 'failed', $profile['role'] ?? null);
            return ['success' => false, 'message' => 'Invalid credentials.'];
        }

        if ($profile['locked_until'] && strtotime($profile['locked_until']) > time()) {
            $this->logs->recordLogin($profile['id'] ?? null, $email, 'locked', $profile['role'] ?? null);
            return ['success' => false, 'message' => 'Account temporarily locked. Try again later.'];
        }

        $auth = $this->db->authLogin($email, $password);
        if (!$auth['ok']) {
            $this->handleFailedLogin($profile, $maxAttempts, $lockMinutes);
            $this->logs->recordLogin($profile['id'] ?? null, $email, 'failed', $profile['role'] ?? null);
            return ['success' => false, 'message' => 'Invalid email/username or password.'];
        }

        $accessToken = $auth['data']['access_token'] ?? '';
        $refreshToken = $auth['data']['refresh_token'] ?? '';
        $user = $auth['data']['user'] ?? [];

        // Reset failed attempts
        if (!empty($profile['id'])) {
            $this->db->from('users', 'PATCH', [
                'failed_login_attempts' => 0,
                'locked_until' => null,
            ], 'id=eq.' . $profile['id'], true);
        }

        $fullProfile = $this->getProfileById($user['id'] ?? $profile['id'], $accessToken);
        if (!$fullProfile) {
            $fullProfile = $profile;
        }

        $this->establishSession($fullProfile, $accessToken, $refreshToken);
        $this->storeUserSession($fullProfile['id'], $accessToken);
        $this->logs->recordLogin($fullProfile['id'], $email, 'success', $fullProfile['role']);

        return [
            'success' => true,
            'message' => 'Login successful.',
            'data' => [
                'role' => $fullProfile['role'],
                'redirect' => $fullProfile['role'] === 'admin' ? 'admin/dashboard.html' : 'student/dashboard.html',
                'user' => $this->publicUser($fullProfile),
            ],
        ];
    }

    public function logout(): void
    {
        $token = $_SESSION['access_token'] ?? null;
        if ($token) {
            $this->db->authLogout($token);
        }
        session_unset();
        session_destroy();
    }

    public function currentUser(): ?array
    {
        if (empty($_SESSION['user_id'])) {
            return null;
        }
        return $_SESSION['user'] ?? null;
    }

    public function accessToken(): ?string
    {
        return $_SESSION['access_token'] ?? null;
    }

    public function requireRole(string $role): bool
    {
        $user = $this->currentUser();
        return $user && ($user['role'] ?? '') === $role;
    }

    private function resolveProfile(string $identifier): array
    {
        $filter = filter_var($identifier, FILTER_VALIDATE_EMAIL)
            ? 'email.eq.' . rawurlencode($identifier)
            : 'username.eq.' . rawurlencode($identifier);

        $res = $this->db->from('users', 'GET', null, 'select=*&' . $filter . '&is_deleted=eq.false', true);
        if ($res['ok'] && !empty($res['data'][0])) {
            return $res['data'][0];
        }
        return [];
    }

    private function getProfileById(?string $id, string $token): ?array
    {
        if (!$id) {
            return null;
        }
        $res = $this->db->from('users', 'GET', null, 'select=*&id=eq.' . $id, false, $token);
        return ($res['ok'] && !empty($res['data'][0])) ? $res['data'][0] : null;
    }

    private function handleFailedLogin(array $profile, int $maxAttempts, int $lockMinutes): void
    {
        if (empty($profile['id'])) {
            return;
        }
        $attempts = (int) ($profile['failed_login_attempts'] ?? 0) + 1;
        $patch = ['failed_login_attempts' => $attempts];
        if ($attempts >= $maxAttempts) {
            $patch['locked_until'] = date('c', time() + ($lockMinutes * 60));
            $patch['failed_login_attempts'] = 0;
        }
        $this->db->from('users', 'PATCH', $patch, 'id=eq.' . $profile['id'], true);
    }

    private function establishSession(array $profile, string $accessToken, string $refreshToken): void
    {
        $_SESSION['user_id'] = $profile['id'];
        $_SESSION['access_token'] = $accessToken;
        $_SESSION['refresh_token'] = $refreshToken;
        $_SESSION['user'] = $this->publicUser($profile);
        $_SESSION['last_activity'] = time();
    }

    private function storeUserSession(string $userId, string $token): void
    {
        $expires = date('c', time() + Env::getInt('SESSION_TIMEOUT', 900));
        $this->db->from('user_sessions', 'POST', [
            'user_id' => $userId,
            'token' => hash('sha256', $token),
            'expires_at' => $expires,
        ], null, true);
    }

    private function publicUser(array $profile): array
    {
        return [
            'id' => $profile['id'],
            'student_id' => $profile['student_id'] ?? '',
            'fullname' => $profile['fullname'] ?? '',
            'email' => $profile['email'] ?? '',
            'username' => $profile['username'] ?? '',
            'role' => $profile['role'] ?? 'student',
        ];
    }
}
