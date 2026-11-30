<?php

declare(strict_types=1);

namespace Grav\Plugin;

use Grav\Common\Plugin;
use Grav\Common\Processors\Events\RequestHandlerEvent;
use Grav\Framework\Psr7\Response;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;

/**
 * Cache serveur des réponses Microlink dans user/data/microlink.
 * Expose /microlink-cache?url=... pour les aperçus de liens.
 */
class MicrolinkPlugin extends Plugin
{
    private const API_URL = 'https://api.microlink.io';
    private const MAX_RESPONSE_BYTES = 2097152;
    private const MAX_IMAGE_BYTES = 5242880;

    public static function getSubscribedEvents(): array
    {
        return [
            'onPluginsInitialized' => ['onPluginsInitialized', 0],
            'onRequestHandlerInit' => ['onRequestHandlerInit', 0],
            'onShortcodeHandlers' => ['onShortcodeHandlers', 0],
        ];
    }

    public function onPluginsInitialized(): void
    {
        if ($this->isAdmin()) {
            return;
        }

        $this->enable(['onTwigSiteVariables' => ['onTwigSiteVariables', 0]]);
    }

    public function onShortcodeHandlers(): void
    {
        if (!isset($this->grav['shortcode'])) {
            return;
        }

        $this->grav['shortcode']->registerAllShortcodes(__DIR__ . '/classes/shortcodes');
    }

    public function onTwigSiteVariables(): void
    {
        $base = rtrim($this->grav['base_url_relative'] ?? '', '/');
        $this->grav['twig']->twig_vars['microlink_cache_url'] = ($base ? $base . '/' : '/') . 'microlink-cache';

        if ($this->config->get('plugins.microlink.built_in_js', true)) {
            $messages = [
                'loading' => $this->translate('PLUGIN_MICROLINK.PREVIEW_LOADING'),
                'unavailable' => $this->translate('PLUGIN_MICROLINK.PREVIEW_UNAVAILABLE'),
            ];
            $script = 'window.GravMicrolinkI18n = ' . json_encode($messages, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) . ';';
            $this->grav['assets']->addInlineJs($script, ['group' => 'bottom', 'priority' => 100]);
        }

        if ($this->config->get('plugins.microlink.built_in_css', true)) {
            $this->grav['assets']->addCss('plugin://microlink/assets/microlink-previews.css', 101);
        }
        if ($this->config->get('plugins.microlink.built_in_js', true)) {
            $this->grav['assets']->addJs('plugin://microlink/assets/microlink-previews.js', ['group' => 'bottom', 'loading' => 'defer']);
        }
    }

    public function onRequestHandlerInit(RequestHandlerEvent $event): void
    {
        $path = trim($event->getRequest()->getUri()->getPath(), '/');
        $base = trim($this->grav['base_url_relative'] ?? '', '/');
        if ($base !== '' && strpos($path . '/', $base . '/') === 0) {
            $path = substr($path, strlen($base));
        }
        $parts = trim($path, '/') === '' ? [] : explode('/', trim($path, '/'));

        if ($parts === ['microlink-cache']) {
            $this->handleApiRequest($event);
            return;
        }

        if (count($parts) === 3 && $parts[0] === 'microlink-cache' && $parts[1] === 'image') {
            $this->handleImageRequest($event, $parts[2]);
        }
    }

    private function handleApiRequest(RequestHandlerEvent $event): void
    {
        parse_str($event->getRequest()->getUri()->getQuery(), $params);
        $rawUrl = $params['url'] ?? null;
        if (!is_string($rawUrl)) {
            $this->setJsonResponse($event, 400, ['status' => 'error', 'message' => $this->translate('PLUGIN_MICROLINK.ERROR_INVALID_URL')]);
            return;
        }

        $url = trim($rawUrl);
        $url = $this->toAbsoluteUrl($url, $event->getRequest()->getUri());
        if ($url === '' || !$this->isPublicHttpUrl($url)) {
            $this->setJsonResponse($event, 400, ['status' => 'error', 'message' => $this->translate('PLUGIN_MICROLINK.ERROR_INVALID_URL')]);
            return;
        }

        $urlNormalized = $this->normalizeUrl($url);
        $cacheKey = md5($urlNormalized);
        $cacheDir = $this->getCacheDir();
        $cacheFile = $cacheDir . '/' . $cacheKey . '.json';
        $ttlSeconds = max(1, min(365, (int) ($this->config->get('plugins.microlink.cache_ttl_days') ?: 7))) * 86400;
        $imageBase = $this->getImageBaseUrl();

        $cached = $this->readFreshCache($cacheFile, $ttlSeconds);
        if ($cached !== null) {
            $data = json_decode($cached, true);
            if (is_array($data)) {
                $this->cacheImagesInData($data, $imageBase);
                $cached = $this->encodeJson($data);
                $this->writeCache($cacheFile, $cached);
            }
            $this->setJsonResponse($event, 200, $cached, $ttlSeconds);
            return;
        }

        $lock = $this->acquireLock($cacheDir, $cacheKey);
        if ($lock !== null) {
            try {
                $cached = $this->readFreshCache($cacheFile, $ttlSeconds);
                if ($cached !== null) {
                    $this->setJsonResponse($event, 200, $cached, $ttlSeconds);
                    return;
                }

                $apiUrl = self::API_URL . '?url=' . rawurlencode($urlNormalized) . '&screenshot=true';
                $json = $this->httpGet($apiUrl, self::MAX_RESPONSE_BYTES, true);
                if ($json === null) {
                    $this->setJsonResponse($event, 502, ['status' => 'error', 'message' => $this->translate('PLUGIN_MICROLINK.ERROR_RETRIEVE_FAILED')]);
                    return;
                }

                $data = json_decode($json, true);
                if (!is_array($data)) {
                    $this->setJsonResponse($event, 502, ['status' => 'error', 'message' => $this->translate('PLUGIN_MICROLINK.ERROR_INVALID_RESPONSE')]);
                    return;
                }

                $this->cacheImagesInData($data, $imageBase);
                $json = $this->encodeJson($data);
                $this->writeCache($cacheFile, $json);
                $this->setJsonResponse($event, 200, $json, $ttlSeconds);
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
            return;
        }

        $this->setJsonResponse($event, 503, ['status' => 'error', 'message' => $this->translate('PLUGIN_MICROLINK.ERROR_PREVIEW_PENDING')]);
    }

    private function handleImageRequest(RequestHandlerEvent $event, string $filename): void
    {
        if (!preg_match('/^[a-f0-9]{32}\.(png|jpe?g|gif|webp|ico)$/i', $filename)) {
            $this->setJsonResponse($event, 404, ['status' => 'error', 'message' => $this->translate('PLUGIN_MICROLINK.ERROR_IMAGE_NOT_FOUND')]);
            return;
        }

        $filePath = $this->getImagesDir() . '/' . $filename;
        if (!is_file($filePath) || !is_readable($filePath)) {
            $this->setJsonResponse($event, 404, ['status' => 'error', 'message' => $this->translate('PLUGIN_MICROLINK.ERROR_IMAGE_NOT_FOUND')]);
            return;
        }

        $body = file_get_contents($filePath);
        if ($body === false) {
            $this->setJsonResponse($event, 404, ['status' => 'error', 'message' => $this->translate('PLUGIN_MICROLINK.ERROR_IMAGE_NOT_FOUND')]);
            return;
        }

        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'ico' => 'image/x-icon'][$extension];
        $event->setResponse(new Response(200, [
            'Content-Type' => $mime,
            'Cache-Control' => 'public, max-age=604800, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ], $body));
    }

    private function translate(string $key): string
    {
        $language = $this->grav['language'] ?? null;
        return $language ? $language->translate($key) : $key;
    }

    private function setJsonResponse(RequestHandlerEvent $event, int $status, $data, int $maxAge = 0): void
    {
        $body = is_string($data) ? $data : $this->encodeJson($data);
        $headers = ['Content-Type' => 'application/json; charset=utf-8', 'X-Content-Type-Options' => 'nosniff'];
        $headers['Cache-Control'] = $maxAge > 0 ? 'private, max-age=' . $maxAge : 'no-store';
        $event->setResponse(new Response($status, $headers, $body));
    }

    private function encodeJson(array $data): string
    {
        try {
            return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            return '{"status":"error","message":' . json_encode($this->translate('PLUGIN_MICROLINK.ERROR_ENCODE_FAILED'), JSON_UNESCAPED_UNICODE) . '}';
        }
    }

    private function getCacheDir(): string
    {
        /** @var UniformResourceLocator $locator */
        $locator = $this->grav['locator'];
        return rtrim($locator->findResource('user://data', true, true), DIRECTORY_SEPARATOR) . '/microlink';
    }

    private function getImagesDir(): string
    {
        return $this->getCacheDir() . '/images';
    }

    private function getImageBaseUrl(): string
    {
        $base = rtrim($this->grav['base_url_relative'] ?? '', '/');
        return ($base ? $base . '/' : '/') . 'microlink-cache/image';
    }

    private function readFreshCache(string $cacheFile, int $ttlSeconds): ?string
    {
        if (!is_file($cacheFile) || (time() - filemtime($cacheFile)) >= $ttlSeconds) {
            return null;
        }
        $content = file_get_contents($cacheFile);
        return is_string($content) && $content !== '' ? $content : null;
    }

    private function writeCache(string $cacheFile, string $content): void
    {
        $cacheDir = dirname($cacheFile);
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0755, true);
        }
        if (is_dir($cacheDir) && is_writable($cacheDir)) {
            @file_put_contents($cacheFile, $content, LOCK_EX);
        }
    }

    /** @return resource|null */
    private function acquireLock(string $cacheDir, string $cacheKey)
    {
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0755, true);
        }
        $handle = @fopen($cacheDir . '/' . $cacheKey . '.lock', 'c');
        if ($handle === false || !flock($handle, LOCK_EX | LOCK_NB)) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            return null;
        }
        return $handle;
    }

    /** Download image URLs returned by Microlink and replace them with local cache URLs. */
    private function cacheImagesInData(array &$data, string $imageBaseUrl): void
    {
        foreach (['image', 'logo', 'screenshot'] as $key) {
            if (!isset($data['data'][$key]['url']) || !is_string($data['data'][$key]['url'])) {
                continue;
            }
            $imageUrl = $data['data'][$key]['url'];
            if (strpos($imageUrl, $imageBaseUrl . '/') === 0 || !$this->isPublicHttpUrl($imageUrl)) {
                continue;
            }

            $hash = md5($imageUrl);
            $content = $this->httpGet($imageUrl, self::MAX_IMAGE_BYTES, false);
            if ($content === null) {
                continue;
            }
            $extension = $this->getImageExtensionFromContent($content);
            if ($extension === null) {
                continue;
            }

            $filename = $hash . '.' . $extension;
            $imagesDir = $this->getImagesDir();
            if (!is_dir($imagesDir)) {
                @mkdir($imagesDir, 0755, true);
            }
            if (is_dir($imagesDir) && is_writable($imagesDir)) {
                $filePath = $imagesDir . '/' . $filename;
                if (!is_file($filePath)) {
                    @file_put_contents($filePath, $content, LOCK_EX);
                }
                if (is_file($filePath)) {
                    $data['data'][$key]['url'] = $imageBaseUrl . '/' . $filename;
                }
            }
        }
    }

    private function getImageExtensionFromContent(string $content): ?string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($content);
        $types = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/x-icon' => 'ico', 'image/vnd.microsoft.icon' => 'ico'];
        return $types[$mime] ?? null;
    }

    private function httpGet(string $url, int $maxBytes, bool $microlinkApi): ?string
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        if ($microlinkApi) {
            $host = parse_url($url, PHP_URL_HOST);
            if ($host !== 'api.microlink.io') {
                return null;
            }
        } elseif (!$this->isPublicHttpUrl($url)) {
            return null;
        }

        $body = '';
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'Grav Microlink Plugin/1.3',
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, $maxBytes): int {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        return $ok !== false && $status >= 200 && $status < 300 && $body !== '' ? $body : null;
    }

    private function toAbsoluteUrl(string $url, $requestUri): string
    {
        if (filter_var($url, FILTER_VALIDATE_URL) !== false) {
            return $url;
        }

        if ($url === '' || $url[0] !== '/') {
            return '';
        }

        $scheme = $requestUri->getScheme();
        $host = $requestUri->getHost();
        if ($scheme === '' || $host === '') {
            return '';
        }

        $port = $requestUri->getPort();
        $authority = $host . ($port !== null && !in_array($port, [80, 443], true) ? ':' . $port : '');
        return $scheme . '://' . $authority . $url;
    }

    private function isPublicHttpUrl(string $url): bool
    {
        if (!preg_match('#^https?://#i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '' || strtolower($host) === 'localhost') {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $this->isPublicIp($host);
        }

        $addresses = gethostbynamel($host) ?: [];
        if ($addresses === [] && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            return false;
        }
        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $record) {
                    if (isset($record['ipv6'])) {
                        $addresses[] = $record['ipv6'];
                    }
                }
            }
        }
        if ($addresses === []) {
            return false;
        }
        foreach (array_unique($addresses) as $address) {
            if (!$this->isPublicIp($address)) {
                return false;
            }
        }
        return true;
    }

    private function isPublicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private function normalizeUrl(string $url): string
    {
        $url = preg_replace('/[?&](?:classes|target|rel)=[^&]*/i', '', $url);
        $url = preg_replace('/\?&/', '?', $url);
        return rtrim(preg_replace('/\?$/', '', $url), '?') ?: $url;
    }
}
