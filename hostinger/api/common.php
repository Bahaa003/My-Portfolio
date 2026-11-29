<?php
declare(strict_types=1);

const SESSION_NAME = 'portfolio_admin_session';
const SESSION_LIFETIME = 28800;

final class ApiError extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 400)
    {
        parent::__construct($message);
    }
}

function config(): array
{
    $configuredPath = getenv('PORTFOLIO_ADMIN_CONFIG');
    $home = getenv('HOME') ?: ($_SERVER['HOME'] ?? '');
    $candidates = array_filter([
        $configuredPath ?: null,
        $home !== '' ? $home . '/private/admin-config.php' : null,
        dirname(__DIR__, 2) . '/private/admin-config.php',
    ]);
    $path = '';
    foreach ($candidates as $candidate) {
        if (is_file($candidate)) {
            $path = $candidate;
            break;
        }
    }

    if ($path === '') {
        throw new ApiError('Admin API configuration is missing.', 500);
    }

    $settings = require $path;
    if (!is_array($settings)) {
        throw new ApiError('Admin API configuration is invalid.', 500);
    }

    foreach ([
        'github_client_id',
        'github_client_secret',
        'github_admin_username',
        'github_repo_owner',
        'github_repo_name',
        'admin_session_secret',
        'public_site_url',
        'github_oauth_callback_url',
    ] as $key) {
        if (!isset($settings[$key]) || !is_string($settings[$key]) || $settings[$key] === '') {
            throw new ApiError("Missing admin configuration value: {$key}.", 500);
        }
    }

    return $settings;
}

function startAdminSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string) SESSION_LIFETIME);
    session_name(SESSION_NAME);
    session_set_cookie_params([
        'lifetime' => SESSION_LIFETIME,
        'path' => '/',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    if (!session_start()) {
        throw new ApiError('Could not start an admin session.', 500);
    }
}

function respond(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function redirectTo(string $url): never
{
    header('Cache-Control: no-store');
    header('Location: ' . $url, true, 302);
    exit;
}

function requestBody(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || strlen($raw) > 8_700_000) {
        throw new ApiError('Request is too large.');
    }

    if ($raw === '') {
        return [];
    }

    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new ApiError('Request body must be valid JSON.');
    }

    return $data;
}

function adminSession(): ?array
{
    startAdminSession();
    $session = $_SESSION['admin'] ?? null;

    if (
        !is_array($session)
        || !isset($session['token'], $session['login'], $session['csrf'], $session['expires_at'])
        || !is_string($session['token'])
        || !is_string($session['login'])
        || !is_string($session['csrf'])
        || !is_int($session['expires_at'])
        || $session['expires_at'] <= time()
    ) {
        unset($_SESSION['admin']);
        return null;
    }

    return $session;
}

function requireAdmin(bool $checkCsrf = false): array
{
    $session = adminSession();
    if ($session === null) {
        throw new ApiError('Authentication required.', 401);
    }

    if ($checkCsrf) {
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!is_string($token) || $token === '' || !hash_equals($session['csrf'], $token)) {
            throw new ApiError('Invalid CSRF token.', 403);
        }
    }

    return $session;
}

function httpJson(string $url, string $method = 'GET', array $headers = [], ?array $payload = null): array
{
    if (!function_exists('curl_init')) {
        throw new ApiError('The PHP cURL extension is required by the admin API.', 500);
    }

    $curl = curl_init($url);
    if ($curl === false) {
        throw new ApiError('Could not initialize the HTTP client.', 500);
    }

    $requestHeaders = array_merge(['Accept: application/json'], $headers);
    $options = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $requestHeaders,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ];

    if ($payload !== null) {
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            curl_close($curl);
            throw new ApiError('Could not encode the GitHub request.', 500);
        }
        $options[CURLOPT_POSTFIELDS] = $encoded;
        $requestHeaders[] = 'Content-Type: application/json';
        $options[CURLOPT_HTTPHEADER] = $requestHeaders;
    }

    curl_setopt_array($curl, $options);
    $raw = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($curl);
    curl_close($curl);

    if (!is_string($raw)) {
        error_log('Portfolio admin HTTP request failed: ' . $curlError);
        throw new ApiError('Could not contact the required service.', 502);
    }

    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new ApiError('The remote service returned an invalid response.', 502);
    }

    return ['status' => $status, 'data' => $data];
}

function githubApi(array $settings, array $session, string $path, string $method = 'GET', ?array $payload = null): array
{
    $url = 'https://api.github.com/repos/'
        . rawurlencode($settings['github_repo_owner']) . '/'
        . rawurlencode($settings['github_repo_name']) . '/contents/' . $path;

    return httpJson($url, $method, [
        'Accept: application/vnd.github+json',
        'Authorization: Bearer ' . $session['token'],
        'X-GitHub-Api-Version: 2022-11-28',
        'User-Agent: Bahaa-Portfolio-Publishing-Studio',
    ], $payload);
}

function githubPath(string $path): string
{
    return implode('/', array_map('rawurlencode', explode('/', $path)));
}

function validCollection(mixed $value): string
{
    if (!is_string($value) || !in_array($value, ['blog', 'writeups'], true)) {
        throw new ApiError('Invalid collection.');
    }

    return $value;
}

function validFilename(mixed $value): string
{
    if (!is_string($value) || !preg_match('/^[a-z0-9][a-z0-9-]{0,89}\.md$/', $value)) {
        throw new ApiError('Invalid article filename.');
    }

    return $value;
}

function validArticlePath(string $collection, mixed $value): string
{
    $prefix = "src/content/{$collection}/";
    if (!is_string($value) || !str_starts_with($value, $prefix)) {
        throw new ApiError('Invalid article path.');
    }

    validFilename(substr($value, strlen($prefix)));
    return $value;
}

function safeSlug(mixed $value): string
{
    if (!is_string($value)) {
        throw new ApiError('A valid slug is required.');
    }

    $slug = strtolower($value);
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
    $slug = trim(substr($slug, 0, 80), '-');

    if ($slug === '') {
        throw new ApiError('A valid slug is required.');
    }

    return $slug;
}

function decodeGithubFile(array $data): string
{
    if (!isset($data['content']) || !is_string($data['content'])) {
        throw new ApiError('GitHub did not return the file content.', 502);
    }

    $content = base64_decode(preg_replace('/\s+/', '', $data['content']) ?? '', true);
    if (!is_string($content)) {
        throw new ApiError('GitHub returned invalid file content.', 502);
    }

    return $content;
}

function parseFrontmatter(string $source): array
{
    if (!preg_match('/^---\s*\R(.*?)\R---\s*\R?(.*)$/s', $source, $matches)) {
        return ['fields' => [], 'body' => $source];
    }

    $fields = [];
    foreach (preg_split('/\R/', $matches[1]) ?: [] as $line) {
        $separator = strpos($line, ':');
        if ($separator === false || $separator < 1) {
            continue;
        }
        $key = trim(substr($line, 0, $separator));
        $raw = trim(substr($line, $separator + 1));
        $decoded = json_decode($raw, true);
        $fields[$key] = json_last_error() === JSON_ERROR_NONE
            ? $decoded
            : trim($raw, " \t\n\r\0\x0B\"'");
    }

    return ['fields' => $fields, 'body' => $matches[2]];
}

function configuredBranch(array $settings): string
{
    $branch = $settings['github_branch'] ?? 'master';
    if (!is_string($branch) || !preg_match('/^[A-Za-z0-9._/-]{1,100}$/', $branch)) {
        throw new ApiError('Configured GitHub branch is invalid.', 500);
    }

    return $branch;
}
