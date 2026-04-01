<?php

declare(strict_types=1);

namespace Imgbox;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use Imgbox\Internal\Constants;
use Psr\Http\Message\ResponseInterface;

final class Client
{
    private GuzzleClient $http;

    private bool $loggingEnabled = true;

    public function __construct(?GuzzleClient $http = null, bool $loggingEnabled = true)
    {
        $this->http = $http ?? new GuzzleClient([
            'base_uri' => Constants::BASE_URL . '/',
            'timeout' => 120,
            'http_errors' => false,
            'headers' => [
                'User-Agent' => 'Mozilla/5.0 (X11; Ubuntu; Linux x86_64; rv:89.0) Gecko/20100101 Firefox/89.0',
                'Connection' => 'keep-alive',
            ],
        ]);
        $this->loggingEnabled = $loggingEnabled;
    }

    public function setLoggingEnabled(bool $enabled): void
    {
        $this->loggingEnabled = $enabled;
    }

    /**
     * @param string|list<string>|array{source: string, filename: string}|list<array{source: string, filename: string}> $images
     * @param array{
     *     auth_cookie?: string,
     *     album_title?: string,
     *     content_type?: 'safe'|'adult',
     *     thumbnail_size?: string,
     *     comments_enabled?: bool,
     *     logger?: bool
     * } $options
     * @return array{ok: bool, message: string, data: mixed}
     */
    public function upload(string|array $images, array $options = []): array
    {
        if (isset($options['logger']) && $options['logger'] === false) {
            $this->loggingEnabled = false;
        }

        try {
            $contentType = ($options['content_type'] ?? 'safe') === 'adult' ? 'adult' : 'safe';
            $thumbnailSize = $options['thumbnail_size'] ?? '100c';
            $commentsEnabled = (bool) ($options['comments_enabled'] ?? false);

            $albumConfig = [
                'gallery' => isset($options['album_title']) && $options['album_title'] !== '',
                'gallery_title' => $options['album_title'] ?? ('Album ' . (string) (int) (microtime(true) * 1000)),
                'comments_enabled' => $commentsEnabled,
            ];

            $authCookie = $options['auth_cookie'] ?? null;
            $token = $authCookie !== null
                ? $this->getToken($albumConfig, $authCookie, Constants::DEFAULT_TOKEN)
                : $this->getToken($albumConfig);

            if (is_string($images)) {
                return $this->uploadSingleString($images, $token, $contentType, $thumbnailSize, $commentsEnabled);
            }

            if ($this->isWithName($images)) {
                return $this->uploadSingleWithName($images, $token, $contentType, $thumbnailSize, $commentsEnabled);
            }

            if (array_is_list($images)) {
                return $this->uploadList($images, $token, $contentType, $thumbnailSize, $commentsEnabled);
            }

            return ['ok' => false, 'message' => 'Invalid images argument.', 'data' => []];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'data' => []];
        }
    }

    /**
     * @param array{auth_cookie?: string, logger?: bool} $options
     * @return array{ok: bool, message: string, data: mixed}
     */
    public function deleteGallery(string $galleryEditUrl, array $options = []): array
    {
        if (isset($options['logger']) && $options['logger'] === false) {
            $this->loggingEnabled = false;
        }

        try {
            if (! $this->isUrl($galleryEditUrl)) {
                throw new \InvalidArgumentException('Url is invalid.');
            }

            $path = $this->pathAfterBase($galleryEditUrl);
            $csrf = isset($options['auth_cookie'])
                ? $this->getAuthCsrf($options['auth_cookie'], Constants::DEFAULT_TOKEN)
                : $this->getCsrfAndCookie();

            $resGallery = $this->get($path);
            $html = (string) $resGallery->getBody();

            if (str_contains($html, 'The specified gallery could not be found')) {
                throw new \RuntimeException('The specified gallery could not be found');
            }

            if (! preg_match('/name="confirmation" type="submit" value="([^"]+)"/', $html, $m)) {
                throw new \RuntimeException('Could not parse confirmation token from gallery page.');
            }
            $confirmation = $m[1];

            $multipart = [
                ['name' => 'utf8', 'contents' => '✓'],
                ['name' => 'authenticity_token', 'contents' => $csrf['csrf_token']],
                ['name' => 'confirmation', 'contents' => $confirmation],
            ];

            $response = $this->postMultipart($path, $multipart, [
                'X-CSRF-Token' => $csrf['csrf_token'],
                'Cookie' => $csrf['cookie'] ?: ($options['auth_cookie'] ?? ''),
                'Referer' => $galleryEditUrl,
            ]);

            if ($response->getStatusCode() === 200) {
                return ['ok' => true, 'message' => 'Gallery has been deleted', 'data' => []];
            }

            return ['ok' => false, 'message' => 'Gallery has not been deleted. Try again.', 'data' => []];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'data' => []];
        }
    }

    /**
     * @param array{isEnabled?: bool, logger?: bool} $options
     * @return array{ok: bool, message: string, data: mixed}
     */
    public function updateComment(string $galleryEditUrl, array $options = []): array
    {
        if (isset($options['logger']) && $options['logger'] === false) {
            $this->loggingEnabled = false;
        }

        try {
            if (! $this->isUrl($galleryEditUrl)) {
                throw new \InvalidArgumentException('Url is invalid.');
            }

            $path = $this->pathAfterBase($galleryEditUrl);
            $csrf = $this->getCsrfAndCookie();

            $resGallery = $this->get($path);
            $html = (string) $resGallery->getBody();

            if (str_contains($html, 'The specified gallery could not be found')) {
                throw new \RuntimeException('The specified gallery could not be found');
            }

            $enabled = (bool) ($options['isEnabled'] ?? false);
            $multipart = [
                ['name' => 'utf8', 'contents' => '✓'],
                ['name' => 'authenticity_token', 'contents' => $csrf['csrf_token']],
                ['name' => 'comments_enabled', 'contents' => $enabled ? '1' : '0'],
                ['name' => 'commit', 'contents' => 'Save'],
            ];

            $response = $this->postMultipart($path, $multipart, [
                'X-CSRF-Token' => $csrf['csrf_token'],
                'Cookie' => $csrf['cookie'],
                'Referer' => $galleryEditUrl,
            ]);

            if ($response->getStatusCode() === 200) {
                return [
                    'ok' => true,
                    'message' => 'Gallery comment has been ' . ($enabled ? 'enabled' : 'disabled') . ' ',
                    'data' => [],
                ];
            }

            return ['ok' => false, 'message' => 'Edit gallery comment failed. Try again.', 'data' => []];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'data' => []];
        }
    }

    /**
     * @param array{
     *     auth_cookie: string,
     *     page?: int,
     *     scope?: 'all'|'unbound',
     *     logger?: bool
     * } $options
     * @return array{ok: bool, message: string, data: mixed}
     */
    public function getImages(array $options): array
    {
        if (isset($options['logger']) && $options['logger'] === false) {
            $this->loggingEnabled = false;
        }

        try {
            $page = $options['page'] ?? 1;
            $scope = $options['scope'] ?? 'all';
            $headers = $this->mergeHeaders([
                'Accept' => 'application/json',
                'Cookie' => $options['auth_cookie'],
                'If-None-Match' => Constants::DEFAULT_TOKEN,
                'sec-ch-ua' => '"Google Chrome";v="93", " Not;A Brand";v="99", "Chromium";v="93"',
                'sec-ch-ua-mobile' => '?0',
                'sec-ch-ua-platform' => '"macOS"',
                'Sec-Fetch-Mode' => 'navigate',
                'Sec-Fetch-Site' => 'same-origin',
                'Sec-Fetch-Use' => '?1',
                'Upgrade-Insecure-Requests' => '1',
                'Referer' => Constants::BASE_URL . '/',
            ]);

            $uri = Constants::PATH_IMAGES . '?&page=' . $page . '&scope=' . $scope;
            $response = $this->get($uri, ['headers' => $headers]);
            $data = json_decode((string) $response->getBody(), true);
            if (! is_array($data)) {
                $data = [];
            }

            $msg = count($data) >= 1
                ? 'Images has been retrieved.'
                : 'Images is empty on page ' . $page;

            return [
                'ok' => true,
                'message' => $msg,
                'data' => [
                    'page' => $page,
                    'total_images' => count($data),
                    'images' => $data,
                ],
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'data' => []];
        }
    }

    /**
     * @param array{
     *     auth_cookie: string,
     *     page?: int,
     *     order_by?: 'updated'|'created'|'title',
     *     logger?: bool
     * } $options
     * @return array{ok: bool, message: string, data: mixed}
     */
    public function getGalleries(array $options): array
    {
        if (isset($options['logger']) && $options['logger'] === false) {
            $this->loggingEnabled = false;
        }

        try {
            $page = $options['page'] ?? 1;
            $orderBy = $options['order_by'] ?? 'updated';
            $headers = $this->mergeHeaders([
                'Accept' => 'application/json',
                'Cookie' => $options['auth_cookie'],
                'If-None-Match' => Constants::DEFAULT_TOKEN,
                'sec-ch-ua' => '"Google Chrome";v="93", " Not;A Brand";v="99", "Chromium";v="93"',
                'sec-ch-ua-mobile' => '?0',
                'sec-ch-ua-platform' => '"macOS"',
                'Sec-Fetch-Mode' => 'navigate',
                'Sec-Fetch-Site' => 'same-origin',
                'Sec-Fetch-Use' => '?1',
                'Upgrade-Insecure-Requests' => '1',
                'Referer' => Constants::BASE_URL . '/galleries',
            ]);

            $uri = Constants::PATH_GALLERIES . '?&page=' . $page . '&orderby=' . $orderBy;
            $response = $this->get($uri, ['headers' => $headers]);
            $data = json_decode((string) $response->getBody(), true);
            if (! is_array($data)) {
                $data = [];
            }

            $msg = count($data) >= 1
                ? 'Gallery has been retrieved.'
                : 'Gallery is empty on page ' . $page;

            return [
                'ok' => true,
                'message' => $msg,
                'data' => [
                    'page' => $page,
                    'total_gallery' => count($data),
                    'images' => $data,
                ],
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'data' => []];
        }
    }

    /**
     * @param list<string> $imagesUrl
     * @param array{auth_cookie: string, logger?: bool} $options
     * @return array{ok: bool, message: string, data: mixed}
     */
    public function deleteImages(array $imagesUrl, array $options): array
    {
        if (isset($options['logger']) && $options['logger'] === false) {
            $this->loggingEnabled = false;
        }

        try {
            $csrf = $this->getAuthCsrf($options['auth_cookie'], Constants::DEFAULT_TOKEN);

            $slugs = array_map(function (string $url): string {
                if ($this->isUrl($url) && str_contains($url, Constants::BASE_URL)) {
                    $prefix = Constants::BASE_URL . '/';
                    return substr($url, strlen($prefix));
                }

                return $url;
            }, $imagesUrl);

            $existing = [];
            foreach ($slugs as $slug) {
                $res = $this->get($slug);
                $body = (string) $res->getBody();
                if (! str_contains($body, '<span>The image in question does not exist.</span>')) {
                    $existing[] = $slug;
                }
            }

            if ($existing === []) {
                return [
                    'ok' => false,
                    'message' => 'Images does not exist. Delete canceled.',
                    'data' => [],
                ];
            }

            $headers = $this->mergeHeaders([
                'sec-ch-ua' => '"Google Chrome";v="93", " Not;A Brand";v="99", "Chromium";v="93"',
                'X-CSRF-TOKEN' => $csrf['csrf_token'],
                'sec-ch-ua-mobile' => '?0',
                'Accept' => 'application/json;charset=UTF-8',
                'Content-Type' => 'application/json, text/plain, */*',
                'X-Requested-With' => 'XMLHttpRequest',
                'sec-ch-ua-platform' => '"macOS"',
                'Origin' => Constants::BASE_URL,
                'Sec-Fetch-Site' => 'same-origin',
                'Sec-Fetch-Mode' => 'cors',
                'Sec-Fetch-Dest' => 'empty',
                'Referer' => Constants::BASE_URL . '/images',
                'Accept-Language' => 'en-US,en;q=0.9,id;q=0.8',
                'Cookie' => $options['auth_cookie'],
            ]);

            $response = $this->postJson(Constants::PATH_DELETE_IMAGES, ['images' => $existing], $headers);
            $payload = (string) $response->getBody();

            if ($payload === 'OK') {
                return [
                    'ok' => true,
                    'message' => count($existing) . ' Images was deleted. ' . (count($imagesUrl) - count($existing)) . ' was not.',
                    'data' => [],
                ];
            }

            return ['ok' => false, 'message' => 'Images not deleted. Try again.', 'data' => []];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => (string) $e->getMessage(), 'data' => []];
        }
    }

    // -------------------------------------------------------------------------
    // Upload branches
    // -------------------------------------------------------------------------

    /**
     * @return array{ok: bool, message: string, data: mixed}
     */
    private function uploadSingleString(string $images, array $token, string $contentType, string $thumbnailSize, bool $commentsEnabled): array
    {
        $result = ['ok' => false, 'message' => '', 'data' => []];

        if ($this->isUrl($images)) {
            $multipart = $this->createMultipart($token, $contentType, $thumbnailSize, $commentsEnabled);
            $data = $this->postImageFromUrl($images, $multipart);
            $result = ['ok' => true, 'message' => 'Image URL has been uploaded.', 'data' => $data];
            $this->addGalleryEditResponse($result, $token);

            return $result;
        }

        if (is_file($images)) {
            $contents = file_get_contents($images);
            if ($contents === false) {
                throw new \RuntimeException('Could not read image file.');
            }
            $multipart = $this->createMultipart($token, $contentType, $thumbnailSize, $commentsEnabled);
            $data = $this->postImageBuffer($contents, $multipart, (string) (int) (microtime(true) * 1000) . '.png');
            $result = ['ok' => true, 'message' => 'Image file has been uploaded.', 'data' => $data];
            $this->addGalleryEditResponse($result, $token);

            return $result;
        }

        return $result;
    }

    /**
     * @param array{source: string, filename: string} $images
     * @return array{ok: bool, message: string, data: mixed}
     */
    private function uploadSingleWithName(array $images, array $token, string $contentType, string $thumbnailSize, bool $commentsEnabled): array
    {
        $source = $images['source'];
        $filename = $images['filename'];

        if ($this->isUrl($source)) {
            $multipart = $this->createMultipart($token, $contentType, $thumbnailSize, $commentsEnabled);
            $data = $this->postImageFromUrl($source, $multipart, $filename);
            $result = ['ok' => true, 'message' => 'Image URL has been uploaded.', 'data' => $data];
            $this->addGalleryEditResponse($result, $token);

            return $result;
        }

        if (is_file($source)) {
            $contents = file_get_contents($source);
            if ($contents === false) {
                throw new \RuntimeException('Could not read image file.');
            }
            $multipart = $this->createMultipart($token, $contentType, $thumbnailSize, $commentsEnabled);
            $data = $this->postImageBuffer($contents, $multipart, $filename . '.png');
            $result = ['ok' => true, 'message' => 'Image file has been uploaded.', 'data' => $data];
            $this->addGalleryEditResponse($result, $token);

            return $result;
        }

        return ['ok' => false, 'message' => '', 'data' => []];
    }

    /**
     * @param list<mixed> $images
     * @return array{ok: bool, message: string, data: mixed}
     */
    private function uploadList(array $images, array $token, string $contentType, string $thumbnailSize, bool $commentsEnabled): array
    {
        $allWithName = $images !== [] && $this->listIsAllWithName($images);

        $promises = [];
        if ($allWithName) {
            foreach ($images as $image) {
                /** @var array{source: string, filename: string} $image */
                $promises[] = $this->promiseUploadOneWithName($image, $token, $contentType, $thumbnailSize, $commentsEnabled);
            }
        } else {
            foreach ($images as $source) {
                if (! is_string($source)) {
                    continue;
                }
                $promises[] = $this->promiseUploadOneString($source, $token, $contentType, $thumbnailSize, $commentsEnabled);
            }
        }

        if ($promises === []) {
            return ['ok' => false, 'message' => 'Image has not been uploaded.', 'data' => [
                'success' => [],
                'failed' => [],
                'successTotal' => 0,
                'failedTotal' => 0,
            ]];
        }

        $settled = Utils::settle($promises)->wait();
        $success = [];
        $failed = [];
        foreach ($settled as $item) {
            if ($item['state'] === 'fulfilled') {
                $value = $item['value'];
                if (is_array($value) && $value !== []) {
                    $success[] = $value[0];
                }
            } else {
                $reason = $item['reason'] ?? null;
                $failed[] = $reason instanceof \Throwable ? $reason->getMessage() : (string) $reason;
            }
        }

        $ok = $success !== [];
        $result = [
            'ok' => $ok,
            'message' => $ok ? 'Image has been uploaded.' : 'Image has not been uploaded.',
            'data' => [
                'success' => $success,
                'failed' => $failed,
                'successTotal' => count($success),
                'failedTotal' => count($failed),
            ],
        ];

        if ($ok) {
            $this->addGalleryEditResponse($result, $token);
        }

        return $result;
    }

    private function promiseUploadOneString(string $source, array $token, string $contentType, string $thumbnailSize, bool $commentsEnabled): PromiseInterface
    {
        try {
            $multipart = $this->createMultipart($token, $contentType, $thumbnailSize, $commentsEnabled);
            if ($this->isUrl($source)) {
                $buffer = $this->urlToBuffer($source);
                $name = (string) (int) (microtime(true) * 1000) . '.png';
            } elseif (is_file($source)) {
                $buffer = file_get_contents($source);
                if ($buffer === false) {
                    return Create::rejectionFor(new \RuntimeException('Could not read file: ' . $source));
                }
                $name = (string) (int) (microtime(true) * 1000) . '.png';
            } else {
                return Create::rejectionFor(new \RuntimeException('Invalid source: ' . $source));
            }

            $opts = $this->optionsForUpload($multipart, $buffer, $name);

            return $this->http->postAsync(Constants::PATH_UPLOAD, $opts)->then(function (ResponseInterface $response): array {
                $data = json_decode((string) $response->getBody(), true);
                if (! is_array($data) || ! isset($data['files'])) {
                    throw new \RuntimeException('Unexpected upload response.');
                }

                return $data['files'];
            });
        } catch (\Throwable $e) {
            return Create::rejectionFor($e);
        }
    }

    /**
     * @param array{source: string, filename: string} $image
     */
    private function promiseUploadOneWithName(array $image, array $token, string $contentType, string $thumbnailSize, bool $commentsEnabled): PromiseInterface
    {
        try {
            $multipart = $this->createMultipart($token, $contentType, $thumbnailSize, $commentsEnabled);
            $source = $image['source'];
            $filename = $image['filename'];

            if ($this->isUrl($source)) {
                $buffer = $this->urlToBuffer($source);
                $name = $filename . '.png';
            } elseif (is_file($source)) {
                $buffer = file_get_contents($source);
                if ($buffer === false) {
                    return Create::rejectionFor(new \RuntimeException('Could not read file: ' . $source));
                }
                $name = $filename . '.png';
            } else {
                return Create::rejectionFor(new \RuntimeException('Invalid source: ' . $source));
            }

            $opts = $this->optionsForUpload($multipart, $buffer, $name);

            return $this->http->postAsync(Constants::PATH_UPLOAD, $opts)->then(function (ResponseInterface $response): array {
                $data = json_decode((string) $response->getBody(), true);
                if (! is_array($data) || ! isset($data['files'])) {
                    throw new \RuntimeException('Unexpected upload response.');
                }

                return $data['files'];
            });
        } catch (\Throwable $e) {
            return Create::rejectionFor($e);
        }
    }

    /**
     * @param list<array{name: string, contents: string, filename?: string}> $baseMultipart
     * @return array<string, mixed>
     */
    private function optionsForUpload(array $baseMultipart, string $buffer, string $filename): array
    {
        $multipart = $baseMultipart;
        $multipart[] = [
            'name' => 'files[]',
            'contents' => $buffer,
            'filename' => $filename,
        ];

        $this->logRequest('POST', Constants::PATH_UPLOAD, $filename);

        return [
            'headers' => $this->mergeHeaders([]),
            'multipart' => $multipart,
        ];
    }

    private function postImageFromUrl(string $url, array $multipart, ?string $filename = null): array
    {
        $buffer = $this->urlToBuffer($url);
        $name = $filename !== null ? $filename . '.png' : ((string) (int) (microtime(true) * 1000) . '.png');

        return $this->postImageBuffer($buffer, $multipart, $name);
    }

    /**
     * @param list<array{name: string, contents: string, filename?: string}> $multipart
     * @return list<mixed>
     */
    private function postImageBuffer(string $buffer, array $multipart, string $filename): array
    {
        $multipart[] = [
            'name' => 'files[]',
            'contents' => $buffer,
            'filename' => $filename,
        ];

        $this->logRequest('POST', Constants::PATH_UPLOAD, $filename);
        $response = $this->http->post(Constants::PATH_UPLOAD, [
            'headers' => $this->mergeHeaders([]),
            'multipart' => $multipart,
        ]);

        $data = json_decode((string) $response->getBody(), true);
        if (! is_array($data) || ! isset($data['files'])) {
            throw new \RuntimeException('Unexpected upload response.');
        }

        return $data['files'];
    }

    private function urlToBuffer(string $url): string
    {
        try {
            $this->logRequest('GET', $url);
            $response = $this->http->get($url, ['http_errors' => false]);

            return (string) $response->getBody();
        } catch (GuzzleException $e) {
            throw new \RuntimeException('Invalid URL Path Error ' . $url, 0, $e);
        }
    }

    /**
     * @return array{token_id: int|string, token_secret: string, gallery_id: string, gallery_secret: string}
     */
    private function getToken(array $albumConfig, ?string $authCookie = null, ?string $defaultToken = null): array
    {
        $csrf = $authCookie !== null
            ? $this->getAuthCsrf($authCookie, $defaultToken ?? Constants::DEFAULT_TOKEN)
            : $this->getCsrfAndCookie();

        $headers = $this->mergeHeaders([
            'X-CSRF-Token' => $csrf['csrf_token'],
            'Cookie' => $authCookie ?? $csrf['cookie'],
        ]);

        try {
            if ($albumConfig['gallery']) {
                $response = $this->http->post(Constants::PATH_TOKEN, [
                    'headers' => $headers,
                    'json' => $albumConfig,
                ]);
            } else {
                $response = $this->http->post(Constants::PATH_TOKEN, [
                    'headers' => $headers,
                ]);
            }

            $data = json_decode((string) $response->getBody(), true);
            if (! is_array($data) || ! isset($data['token_id'], $data['token_secret'])) {
                throw new \RuntimeException('Failed to get Token. Try Again');
            }

            return [
                'token_id' => $data['token_id'],
                'token_secret' => (string) $data['token_secret'],
                'gallery_id' => isset($data['gallery_id']) ? (string) $data['gallery_id'] : 'null',
                'gallery_secret' => isset($data['gallery_secret']) ? (string) $data['gallery_secret'] : 'null',
            ];
        } catch (GuzzleException $e) {
            throw new \RuntimeException('Failed to get Token. Try Again', 0, $e);
        }
    }

    /**
     * @return array{csrf_token: string, cookie: string}
     */
    private function getCsrfAndCookie(): array
    {
        try {
            $jar = new CookieJar();
            $response = $this->http->get(Constants::PATH_ROOT, ['cookies' => $jar]);
            $html = (string) $response->getBody();

            if (! preg_match('/<input name="authenticity_token" type="hidden" value=(["\']?)([^"\'>\s]+)\1/', $html, $m)) {
                if (preg_match('/<input name="authenticity_token" type="hidden" value="([^"]+)"/', $html, $m2)) {
                    $csrf = $m2[1];
                } else {
                    throw new \RuntimeException('CSRF not found');
                }
            } else {
                $csrf = $m[2];
            }

            $cookie = '';
            foreach ($jar->toArray() as $c) {
                if (($c['Name'] ?? '') !== '') {
                    $cookie .= $c['Name'] . '=' . $c['Value'] . '; ';
                }
            }
            $cookie = rtrim($cookie, '; ');

            return ['csrf_token' => $csrf, 'cookie' => $cookie];
        } catch (GuzzleException $e) {
            throw new \RuntimeException('Failed to get CSRF-Token and Cookie. Try Again', 0, $e);
        }
    }

    /**
     * @return array{csrf_token: string, cookie: string}
     */
    private function getAuthCsrf(string $authCookie, string $token): array
    {
        $headers = $this->mergeHeaders([
            'sec-ch-ua' => '"Google Chrome";v="93", " Not;A Brand";v="99", "Chromium";v="93"',
            'Cookie' => $authCookie,
            'If-None-Match' => $token,
            'sec-ch-ua-mobile' => '?0',
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.9',
            'sec-ch-ua-platform' => '"macOS"',
            'Origin' => Constants::BASE_URL,
            'Sec-Fetch-Site' => 'same-origin',
            'Sec-Fetch-Mode' => 'cors',
            'Sec-Fetch-Dest' => 'empty',
            'Referer' => Constants::BASE_URL . '/',
            'Accept-Language' => 'en-US,en;q=0.9,id;q=0.8',
        ]);

        try {
            $response = $this->http->get('images', ['headers' => $headers]);
            $html = (string) $response->getBody();
            if (! preg_match('/<meta content="(.*?)" name="csrf-token"/', $html, $m)) {
                throw new \RuntimeException('CSRF meta not found');
            }

            return ['csrf_token' => $m[1], 'cookie' => ''];
        } catch (GuzzleException $e) {
            throw new \RuntimeException('Failed to get CSRF-Token and Cookie. Try Again', 0, $e);
        }
    }

    /**
     * @return list<array{name: string, contents: string}>
     */
    private function createMultipart(array $token, string $contentType, string $thumbnailSize, bool $commentsEnabled): array
    {
        return [
            ['name' => 'token_id', 'contents' => (string) $token['token_id']],
            ['name' => 'token_secret', 'contents' => $token['token_secret']],
            ['name' => 'gallery_id', 'contents' => $token['gallery_id']],
            ['name' => 'gallery_secret', 'contents' => $token['gallery_secret']],
            ['name' => 'content_type', 'contents' => $contentType === 'safe' ? '1' : '2'],
            ['name' => 'thumbnail_size', 'contents' => $thumbnailSize],
            ['name' => 'comments_enabled', 'contents' => $commentsEnabled ? '1' : '0'],
        ];
    }

    /**
     * @param array{ok: bool, message: string, data: mixed} $result
     * @param array{gallery_id: string, gallery_secret: string} $token
     */
    private function addGalleryEditResponse(array &$result, array $token): void
    {
        if ($token['gallery_id'] !== 'null') {
            if (! is_array($result['data'])) {
                $result['data'] = [];
            }
            $result['data']['gallery_edit'] = Constants::BASE_URL . '/' . Constants::PATH_GALLERY_EDIT . '/' . $token['gallery_id'] . '/' . $token['gallery_secret'];
        }
    }

    private function isUrl(string $value): bool
    {
        if ($value === '') {
            return false;
        }

        return filter_var($value, FILTER_VALIDATE_URL) !== false;
    }

    private function pathAfterBase(string $galleryEditUrl): string
    {
        $prefix = Constants::BASE_URL . '/';
        if (! str_starts_with($galleryEditUrl, $prefix)) {
            throw new \InvalidArgumentException('Url is invalid.');
        }

        return substr($galleryEditUrl, strlen($prefix));
    }

    private function logRequest(string $method, string $uri, string $extra = ''): void
    {
        if (! $this->loggingEnabled) {
            return;
        }

        $line = strtoupper($method) . ' request to ' . $uri . ($extra !== '' ? ' with ' . $extra : '');
        error_log($line);
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function mergeHeaders(array $overrides): array
    {
        $base = [
            'DNT' => '1',
            'Origin' => Constants::BASE_URL,
            'Referer' => Constants::BASE_URL . '/',
            'Accept' => 'application/json, text/javascript, */*; q=0.01',
            'Connection' => 'keep-alive',
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept-Language' => 'en-US,en;q=0.5',
            'Accept-Encoding' => 'gzip, deflate, br',
            'Sec-GPC' => '1',
        ];

        foreach ($overrides as $k => $v) {
            $base[$k] = $v;
        }

        return $base;
    }

    private function get(string $uri, array $options = []): ResponseInterface
    {
        $this->logRequest('GET', $uri);
        $opts = $options;
        $opts['headers'] = $this->mergeHeaders($opts['headers'] ?? []);

        return $this->http->get($uri, $opts);
    }

    /**
     * @param list<array{name: string, contents: string}> $multipart
     * @param array<string, string> $extraHeaders
     */
    private function postMultipart(string $uri, array $multipart, array $extraHeaders): ResponseInterface
    {
        $this->logRequest('POST', $uri);
        $headers = $this->mergeHeaders($extraHeaders);

        return $this->http->post($uri, [
            'headers' => $headers,
            'multipart' => $multipart,
        ]);
    }

    /**
     * @param array<string, mixed> $json
     * @param array<string, string> $headers
     */
    private function postJson(string $uri, array $json, array $headers): ResponseInterface
    {
        $this->logRequest('POST', $uri);

        return $this->http->post($uri, [
            'headers' => $this->mergeHeaders($headers),
            'json' => $json,
        ]);
    }

    private function isWithName(mixed $images): bool
    {
        return is_array($images) && isset($images['source']) && array_key_exists('filename', $images);
    }

    /**
     * @param list<mixed> $images
     */
    private function listIsAllWithName(array $images): bool
    {
        foreach ($images as $f) {
            if (! is_array($f) || ! isset($f['source'])) {
                return false;
            }
        }

        return true;
    }
}
