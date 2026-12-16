<?php

declare(strict_types=1);

namespace Hyperf\ApiDocs\Swagger;

use Hyperf\ApiDocs\Annotation\Api;
use Hyperf\ApiDocs\Exception\ApiDocsException;
use Hyperf\ApiDocs\Listener\BootAppRouteListener;
use Hyperf\Context\Context;
use Psr\Http\Message\ResponseInterface as PsrResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

#[Api(hidden: true)]
class SwaggerUiController extends SwaggerController
{
    protected string $swaggerUiPath = BASE_PATH . '/vendor/tangwei/knife4j-ui/dist';

    public function swagger(): PsrResponseInterface
    {
        $filePath = $this->docsWebPath . '/swagger.html';
        $contents = file_get_contents($filePath);
        $contents = str_replace('{{$prefixUrl}}', $this->swaggerConfig->getPrefixUrl(), $contents);
        $contents = str_replace('{{$path}}', $this->swaggerConfig->getPrefixSwaggerResources(), $contents);
        // $contents = str_replace('{{$url}}', $this->getSwaggerFileUrl(BootAppRouteListener::$httpServerName), $contents);
        $serverNameAll = array_reverse($this->swaggerOpenApi->serverNameAll);
        $urls = '';
        foreach ($serverNameAll as $serverName) {
            $url = $this->getSwaggerFileUrl($serverName);
            $urls .= "{url: '{$url}', name: '{$serverName} server'},";
        }
        $contents = str_replace('"{{$urls}}"', $urls, $contents);
        return $this->htmlResponse($contents);
    }

    public function redoc(): PsrResponseInterface
    {
        $filePath = $this->docsWebPath . '/redoc.html';
        $contents = file_get_contents($filePath);
        $contents = str_replace('{{$url}}', $this->getSwaggerFileUrl($this->resolveUiServerName()), $contents);
        return $this->htmlResponse($contents);
    }

    public function rapidoc(): PsrResponseInterface
    {
        // https://rapidocweb.com/examples.html
        $filePath = $this->docsWebPath . '/rapidoc.html';
        $contents = file_get_contents($filePath);
        $contents = str_replace('{{$url}}', $this->resolveUiServerName() . '.' . $this->swaggerConfig->getFormat(), $contents);
        return $this->htmlResponse($contents);
    }

    public function scalar(): PsrResponseInterface
    {
        // https://github.com/scalar/scalar
        $serverNameAll = array_reverse($this->swaggerOpenApi->serverNameAll);
        $urls = '';
        foreach ($serverNameAll as $serverName) {
            $url = $this->getSwaggerFileUrl($serverName);
            $urls .= "{url: '{$url}', title: '{$serverName} server'},";
        }
        $filePath = $this->docsWebPath . '/scalar.html';
        $contents = file_get_contents($filePath);
        $contents = str_replace('"{{$urls}}"', $urls, $contents);

        return $this->htmlResponse($contents);
    }

    public function knife4j()
    {
        $filePath = $this->swaggerUiPath . '/doc.html';
        $contents = file_get_contents($filePath);
        // 隐藏页脚
        $contents = str_replace('</head>', '<style>.globalFooter{display:none !important}.knife4j-body-content{height:calc(100vh - 109px) !important}</style></head>', $contents);
        return $this->htmlResponse($contents);
    }

    public function swaggerResources()
    {
        $serverNameAll = array_reverse($this->swaggerOpenApi->serverNameAll);
        $urls = [];
        foreach ($serverNameAll as $serverName) {
            $urls[] = [
                'name' => "{$serverName} server",
                'url' => $serverName . '.' . $this->swaggerConfig->getFormat(),
            ];
        }

        return $urls;
    }

    /**
     * 适配knife4j 4.5.0版本
     * https://gitee.com/xiaoym/knife4j/issues/I986E2.
     */
    public function swaggerConfig(): array
    {
        $urls = $this->swaggerResources();
        $data['urls'] = $urls;
        return $data;
    }

    public function knife4jFile(string $file): PsrResponseInterface
    {
        $file = $this->sanitizeFilePath($file);
        $filePath = $this->swaggerUiPath . '/webjars/' . $file;
        $realBasePath = realpath($this->swaggerUiPath . '/webjars');
        $realFilePath = realpath($filePath);
        if ($realFilePath === false || $realBasePath === false || ! str_starts_with($realFilePath, $realBasePath . DIRECTORY_SEPARATOR)) {
            throw ApiDocsException::fileNotFound($file);
        }
        return $this->fileResponse($filePath);
    }

    public function favicon(): PsrResponseInterface
    {
        $file = $this->docsWebPath . '/favicon.png';
        return $this->fileResponse($file);
    }

    protected function resolveUiServerName(): string
    {
        $request = Context::get(ServerRequestInterface::class);
        if ($request instanceof ServerRequestInterface) {
            $server = $request->getQueryParams()['server'] ?? null;
            if (is_string($server) && $server !== '' && in_array($server, $this->swaggerOpenApi->serverNameAll, true)) {
                return $server;
            }
        }
        if (isset(BootAppRouteListener::$httpServerName) && BootAppRouteListener::$httpServerName !== '') {
            return BootAppRouteListener::$httpServerName;
        }
        return $this->swaggerOpenApi->serverNameAll[0] ?? 'http';
    }

    protected function sanitizeFilePath(string $file): string
    {
        do {
            $file = str_replace(['..', '\\', "\0"], '', $file, $count);
        } while ($count > 0);

        return ltrim($file, '/');
    }
}
