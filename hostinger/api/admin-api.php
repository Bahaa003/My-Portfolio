<?php
declare(strict_types=1);

require_once __DIR__ . '/common.php';

function githubFailure(array $result, string $fallback): never
{
    $message = $result['data']['message'] ?? $fallback;
    throw new ApiError(is_string($message) ? $message : $fallback, $result['status'] ?: 502);
}

function fileSha(mixed $value): string
{
    if (!is_string($value) || !preg_match('/^[a-f0-9]{40}$/i', $value)) {
        throw new ApiError('A valid file SHA is required.');
    }

    return $value;
}

try {
    $settings = config();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'POST'], true)) {
        header('Allow: GET, POST');
        throw new ApiError('Method not allowed.', 405);
    }

    $session = requireAdmin($method === 'POST');
    $data = $method === 'POST' ? requestBody() : [];
    $action = $_GET['action'] ?? $data['action'] ?? 'list';
    if (!is_string($action)) {
        throw new ApiError('Invalid action.');
    }

    $collection = validCollection($_GET['collection'] ?? $data['collection'] ?? null);
    $branch = configuredBranch($settings);

    if ($action === 'list') {
        $result = githubApi(
            $settings,
            $session,
            githubPath("src/content/{$collection}") . '?ref=' . rawurlencode($branch),
        );
        if ($result['status'] !== 200 || !array_is_list($result['data'])) {
            githubFailure($result, 'Could not list articles.');
        }

        $articles = [];
        foreach ($result['data'] as $item) {
            if (
                !is_array($item)
                || ($item['type'] ?? '') !== 'file'
                || !is_string($item['name'] ?? null)
                || !str_ends_with($item['name'], '.md')
                || str_starts_with($item['name'], '_')
                || !is_string($item['path'] ?? null)
            ) {
                continue;
            }

            validArticlePath($collection, $item['path']);
            $file = githubApi(
                $settings,
                $session,
                githubPath($item['path']) . '?ref=' . rawurlencode($branch),
            );
            if ($file['status'] !== 200) {
                githubFailure($file, 'Could not read article metadata.');
            }

            $parsed = parseFrontmatter(decodeGithubFile($file['data']));
            $articles[] = array_merge([
                'name' => $item['name'],
                'path' => $item['path'],
                'sha' => $item['sha'] ?? null,
            ], $parsed['fields'], [
                'wordCount' => preg_match_all('/\S+/u', trim($parsed['body'])) ?: 0,
            ]);
        }

        usort($articles, static function (array $left, array $right): int {
            $leftDate = (string) ($left['updatedDate'] ?? $left['date'] ?? '');
            $rightDate = (string) ($right['updatedDate'] ?? $right['date'] ?? '');
            return strcmp($rightDate, $leftDate);
        });
        respond($articles);
    }

    if ($action === 'read') {
        $path = validArticlePath($collection, $_GET['path'] ?? null);
        $result = githubApi(
            $settings,
            $session,
            githubPath($path) . '?ref=' . rawurlencode($branch),
        );
        if ($result['status'] !== 200) {
            githubFailure($result, 'Could not read article.');
        }

        respond([
            'path' => $path,
            'sha' => $result['data']['sha'] ?? null,
            'content' => decodeGithubFile($result['data']),
        ]);
    }

    if ($method !== 'POST') {
        throw new ApiError('This action requires POST.', 405);
    }

    if ($action === 'save') {
        $slug = safeSlug($data['slug'] ?? null);
        $filename = $slug . '.md';
        $path = "src/content/{$collection}/{$filename}";
        $content = $data['content'] ?? null;
        if (!is_string($content) || $content === '' || strlen($content) > 500_000) {
            throw new ApiError('Article content is invalid or too large.');
        }

        $payload = [
            'message' => (isset($data['sha']) ? 'Update' : 'Add') . " {$collection} article: {$filename}",
            'content' => base64_encode($content),
            'branch' => $branch,
        ];
        if (isset($data['sha'])) {
            $payload['sha'] = fileSha($data['sha']);
        }

        $result = githubApi($settings, $session, githubPath($path), 'PUT', $payload);
        if (!in_array($result['status'], [200, 201], true)) {
            githubFailure($result, 'Could not save article.');
        }

        $previousPath = $data['previousPath'] ?? null;
        $previousSha = $data['previousSha'] ?? null;
        if ($previousPath !== null && $previousPath !== $path) {
            $oldPath = validArticlePath($collection, $previousPath);
            $oldSha = fileSha($previousSha);
            $removed = githubApi($settings, $session, githubPath($oldPath), 'DELETE', [
                'message' => "Rename {$collection} article to: {$filename}",
                'sha' => $oldSha,
                'branch' => $branch,
            ]);
            if ($removed['status'] !== 200) {
                githubFailure($removed, 'Article saved, but the previous slug could not be removed.');
            }
        }

        respond([
            'ok' => true,
            'path' => $path,
            'sha' => $result['data']['content']['sha'] ?? null,
            'commit' => $result['data']['commit']['sha'] ?? null,
        ]);
    }

    if ($action === 'delete') {
        $path = validArticlePath($collection, $data['path'] ?? null);
        $sha = fileSha($data['sha'] ?? null);
        $result = githubApi($settings, $session, githubPath($path), 'DELETE', [
            'message' => "Delete {$collection} article",
            'sha' => $sha,
            'branch' => $branch,
        ]);
        if ($result['status'] !== 200) {
            githubFailure($result, 'Could not delete article.');
        }

        respond(['ok' => true]);
    }

    if ($action === 'upload') {
        $filename = $data['name'] ?? '';
        if (!is_string($filename) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,99}$/', $filename)) {
            throw new ApiError('Unsupported image filename.');
        }

        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $mimeTypes = [
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
        ];
        if (!isset($mimeTypes[$extension])) {
            throw new ApiError('Unsupported image filename.');
        }

        $encoded = $data['contentBase64'] ?? null;
        if (!is_string($encoded) || strlen($encoded) > 8_000_000) {
            throw new ApiError('Image is too large.');
        }
        $encoded = preg_replace('/^data:image\/[a-zA-Z0-9.+-]+;base64,/', '', $encoded) ?? '';
        $bytes = base64_decode($encoded, true);
        if (!is_string($bytes) || strlen($bytes) > 6_000_000) {
            throw new ApiError('Image is too large or invalid.');
        }

        $image = getimagesizefromstring($bytes);
        if (!is_array($image) || ($image['mime'] ?? '') !== $mimeTypes[$extension]) {
            throw new ApiError('Image contents do not match the selected file type.');
        }

        $slug = safeSlug($data['slug'] ?? null);
        $storedName = (string) floor(microtime(true) * 1000) . '-' . $filename;
        $path = "public/uploads/{$collection}/{$slug}/{$storedName}";
        $result = githubApi($settings, $session, githubPath($path), 'PUT', [
            'message' => "Add {$collection} image: {$filename}",
            'content' => base64_encode($bytes),
            'branch' => $branch,
        ]);
        if (!in_array($result['status'], [200, 201], true)) {
            githubFailure($result, 'Could not upload image.');
        }

        respond([
            'ok' => true,
            'url' => "/uploads/{$collection}/{$slug}/{$storedName}",
            'mime' => $mimeTypes[$extension],
        ]);
    }

    throw new ApiError('Unknown action.', 400);
} catch (ApiError $error) {
    if (!headers_sent()) {
        respond(['error' => $error->getMessage()], $error->status);
    }
    error_log($error->getMessage());
} catch (Throwable $error) {
    error_log('Portfolio admin API error: ' . $error->getMessage());
    if (!headers_sent()) {
        respond(['error' => 'Admin API request failed.'], 500);
    }
}
