<?php
namespace App\Controllers;

use App\Helpers\Response;
use App\Helpers\Security;
use App\Helpers\Validator;
use App\Services\AuthService;

class AuthController
{
    private AuthService $auth;

    public function __construct()
    {
        $this->auth = new AuthService();
    }

    public function csrf(): void
    {
        Response::success(['token' => Security::csrfToken()]);
    }

    public function register(): void
    {
        $body = Security::jsonBody();
        $errors = Validator::registration($body);
        if ($errors) {
            Response::error('Validation failed.', 422, $errors);
        }
        $result = $this->auth->register($body);
        if (!$result['success']) {
            Response::error($result['message'], 400);
        }
        Response::success(null, $result['message'], 201);
    }

    public function login(): void
    {
        $body = Security::jsonBody();
        $identifier = trim($body['identifier'] ?? $body['email'] ?? $body['username'] ?? '');
        $password = $body['password'] ?? '';
        if ($identifier === '' || $password === '') {
            Response::error('Email/username and password are required.');
        }
        $result = $this->auth->login($identifier, $password);
        if (!$result['success']) {
            Response::error($result['message'], 401);
        }
        Response::success($result['data'], $result['message']);
    }

    public function logout(): void
    {
        $this->auth->logout();
        Response::success(null, 'Logged out.');
    }

    public function me(): void
    {
        $user = $this->auth->currentUser();
        if (!$user) {
            Response::error('Not authenticated.', 401);
        }
        Response::success(['user' => $user]);
    }
}
