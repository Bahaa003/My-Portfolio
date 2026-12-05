<?php
declare(strict_types=1);

require_once __DIR__ . '/common.php';

try {
    $settings = config();
    startAdminSession();
    $route = $_GET['route'] ?? 'start';

    if ($route === 'start') {
        $state = bin2hex(random_bytes(32));
        $_SESSION['oauth_state'] = $state;

        $query = http_build_query([
            'client_id' => $settings['github_client_id'],
            'redirect_uri' => $settings['github_oauth_callback_url'],
            'scope' => 'public_repo',
            'state' => $state,
        ]);
        redirectTo('https://github.com/login/oauth/authorize?' . $query);
    }

    if ($route === 'callback') {
        $providedState = $_GET['state'] ?? '';
        $expectedState = $_SESSION['oauth_state'] ?? '';
        unset($_SESSION['oauth_state']);

        if (
            !is_string($providedState)
            || !is_string($expectedState)
            || $providedState === ''
            || !hash_equals($expectedState, $providedState)
        ) {
            throw new ApiError('Invalid OAuth state.', 400);
        }

        if (isset($_GET['error'])) {
            throw new ApiError('GitHub authorization was not completed.', 401);
        }

        $code = $_GET['code'] ?? '';
        if (!is_string($code) || $code === '') {
            throw new ApiError('GitHub did not return an authorization code.', 400);
        }

        $tokenResponse = httpJson(
            'https://github.com/login/oauth/access_token',
            'POST',
            ['Accept: application/json', 'User-Agent: Bahaa-Portfolio-Publishing-Studio'],
            [
                'client_id' => $settings['github_client_id'],
                'client_secret' => $settings['github_client_secret'],
                'code' => $code,
                'redirect_uri' => $settings['github_oauth_callback_url'],
            ],
        );
        $token = $tokenResponse['data']['access_token'] ?? null;
        if ($tokenResponse['status'] !== 200 || !is_string($token) || $token === '') {
            throw new ApiError('GitHub authorization failed.', 401);
        }

        $userResponse = httpJson('https://api.github.com/user', 'GET', [
            'Accept: application/vnd.github+json',
            'Authorization: Bearer ' . $token,
            'X-GitHub-Api-Version: 2022-11-28',
            'User-Agent: Bahaa-Portfolio-Publishing-Studio',
        ]);
        $login = $userResponse['data']['login'] ?? null;
        if (
            $userResponse['status'] !== 200
            || !is_string($login)
            || strtolower($login) !== strtolower($settings['github_admin_username'])
        ) {
            throw new ApiError('This GitHub account is not allowed to access the editor.', 403);
        }

        session_regenerate_id(true);
        $_SESSION['admin'] = [
            'token' => $token,
            'login' => $login,
            'csrf' => bin2hex(random_bytes(24)),
            'expires_at' => time() + SESSION_LIFETIME,
        ];
        redirectTo(rtrim($settings['public_site_url'], '/') . '/admin?login=success');
    }

    if ($route === 'me') {
        $session = adminSession();
        if ($session === null) {
            respond(['authenticated' => false], 401);
        }
        respond(['authenticated' => true, 'login' => $session['login'], 'csrf' => $session['csrf']]);
    }

    if ($route === 'logout') {
        $_SESSION = [];
        session_destroy();
        setcookie(SESSION_NAME, '', [
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        redirectTo(rtrim($settings['public_site_url'], '/') . '/admin');
    }

    throw new ApiError('Unknown auth route.', 404);
} catch (ApiError $error) {
    if (!headers_sent()) {
        respond(['error' => $error->getMessage()], $error->status);
    }
    error_log($error->getMessage());
} catch (Throwable $error) {
    error_log('Portfolio admin auth error: ' . $error->getMessage());
    if (!headers_sent()) {
        respond(['error' => 'Authentication service is unavailable.'], 500);
    }
}
