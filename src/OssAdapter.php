<?php

declare(strict_types=1);

namespace Overtrue\Flysystem\Oss;

use AlibabaCloud\Oss\V2\Client;
use AlibabaCloud\Oss\V2\Exception\OperationException;
use AlibabaCloud\Oss\V2\Exception\ServiceException;
use AlibabaCloud\Oss\V2\Models;
use AlibabaCloud\Oss\V2\Utils;
use DateTimeInterface;
use League\Flysystem\ChecksumProvider;
use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\PathPrefixer;
use League\Flysystem\UnableToCheckDirectoryExistence;
use League\Flysystem\UnableToCheckFileExistence;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToGeneratePublicUrl;
use League\Flysystem\UnableToGenerateTemporaryUrl;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToProvideChecksum;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\UrlGeneration\PublicUrlGenerator;
use League\Flysystem\UrlGeneration\TemporaryUrlGenerator;
use League\Flysystem\Visibility;
use Overtrue\Flysystem\Oss\Contracts\OssClientContract;
use Throwable;

class OssAdapter implements ChecksumProvider, FilesystemAdapter, PublicUrlGenerator, TemporaryUrlGenerator
{
    private readonly OssConfiguration $configuration;

    private readonly PathPrefixer $prefixer;

    private OssClientContract $client;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config, ?Client $client = null, ?OssClientContract $clientContract = null)
    {
        $this->configuration = new OssConfiguration($config);
        $this->prefixer = new PathPrefixer($this->configuration->prefix());

        if ($clientContract !== null) {
            $this->client = $clientContract;
        } elseif ($client !== null) {
            $this->client = new SdkOssClient($client);
        } else {
            $this->client = new SdkOssClient(new Client($this->configuration->buildSdkConfig()));
        }
    }

    public function fileExists(string $path): bool
    {
        try {
            return $this->client->isObjectExist(
                $this->configuration->bucket(),
                $this->prefixedPath($path)
            );
        } catch (Throwable $exception) {
            throw UnableToCheckFileExistence::forLocation($path, $exception);
        }
    }

    public function directoryExists(string $path): bool
    {
        try {
            $directoryKey = $this->prefixer->prefixDirectoryPath($path);

            if ($this->client->isObjectExist($this->configuration->bucket(), rtrim($directoryKey, '/'))) {
                return true;
            }

            if ($this->client->isObjectExist($this->configuration->bucket(), $directoryKey)) {
                return true;
            }

            $request = new Models\ListObjectsV2Request($this->configuration->bucket());
            $request->prefix = $directoryKey;
            $request->delimiter = '/';
            $request->maxKeys = 1;

            $result = $this->client->listObjectsV2($request);

            return ! empty($result->contents) || ! empty($result->commonPrefixes);
        } catch (Throwable $exception) {
            throw UnableToCheckDirectoryExistence::forLocation($path, $exception);
        }
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $request = $this->buildPutRequest($path, $config);
        $request->body = Utils::streamFor($contents);

        try {
            $this->client->putObject($request, $this->requestOptions($config));
        } catch (Throwable $exception) {
            throw UnableToWriteFile::atLocation($path, $exception->getMessage(), $exception);
        }
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        $request = $this->buildPutRequest($path, $config);
        $request->body = Utils::streamFor($contents);

        try {
            $this->client->putObject($request, $this->requestOptions($config));
        } catch (Throwable $exception) {
            throw UnableToWriteFile::atLocation($path, $exception->getMessage(), $exception);
        }
    }

    public function read(string $path): string
    {
        if ($this->shouldReadFromCdn()) {
            $contents = @file_get_contents($this->getUrl($path));

            if ($contents === false) {
                throw UnableToReadFile::fromLocation($path);
            }

            return $contents;
        }

        $request = new Models\GetObjectRequest($this->configuration->bucket(), $this->prefixedPath($path));

        try {
            $result = $this->client->getObject($request);
        } catch (Throwable $exception) {
            if ($this->isNotFound($exception)) {
                throw UnableToReadFile::fromLocation($path, $exception->getMessage(), $exception);
            }

            throw UnableToReadFile::fromLocation($path, $exception->getMessage(), $exception);
        }

        if ($result->body === null) {
            return '';
        }

        return (string) $result->body;
    }

    public function readStream(string $path)
    {
        $request = new Models\GetObjectRequest($this->configuration->bucket(), $this->prefixedPath($path));

        try {
            $result = $this->client->getObject($request, ['request_options' => ['stream' => true]]);
        } catch (Throwable $exception) {
            throw UnableToReadFile::fromLocation($path, $exception->getMessage(), $exception);
        }

        if ($result->body === null) {
            return fopen('php://memory', 'r+');
        }

        $stream = $result->body->detach();

        if (! is_resource($stream)) {
            throw UnableToReadFile::fromLocation($path, 'Could not detach response stream.');
        }

        return $stream;
    }

    public function delete(string $path): void
    {
        $request = new Models\DeleteObjectRequest($this->configuration->bucket(), $this->prefixedPath($path));

        try {
            $this->client->deleteObject($request);
        } catch (Throwable $exception) {
            throw UnableToDeleteFile::atLocation($path, $exception->getMessage(), $exception);
        }
    }

    public function deleteDirectory(string $path): void
    {
        $directoryPrefix = $this->prefixer->prefixDirectoryPath($path);

        try {
            foreach ($this->listAllObjects($directoryPrefix) as $key) {
                $this->client->deleteObject(new Models\DeleteObjectRequest($this->configuration->bucket(), $key));
            }
        } catch (Throwable $exception) {
            throw UnableToDeleteDirectory::atLocation($path, $exception->getMessage(), $exception);
        }
    }

    public function createDirectory(string $path, Config $config): void
    {
        $request = new Models\PutObjectRequest(
            $this->configuration->bucket(),
            $this->prefixer->prefixDirectoryPath($path)
        );
        $request->body = Utils::streamFor('');

        try {
            $this->client->putObject($request, $this->requestOptions($config));
        } catch (Throwable $exception) {
            throw UnableToCreateDirectory::atLocation($path, $exception->getMessage(), $exception);
        }
    }

    public function setVisibility(string $path, string $visibility): void
    {
        $request = new Models\PutObjectAclRequest(
            $this->configuration->bucket(),
            $this->prefixedPath($path),
            $this->normalizeVisibility($visibility)
        );

        try {
            $this->client->putObjectAcl($request);
        } catch (Throwable $exception) {
            throw UnableToSetVisibility::atLocation($path, $exception->getMessage(), $exception);
        }
    }

    public function visibility(string $path): FileAttributes
    {
        try {
            $result = $this->client->getObjectAcl(new Models\GetObjectAclRequest(
                $this->configuration->bucket(),
                $this->prefixedPath($path)
            ));
        } catch (Throwable $exception) {
            throw UnableToRetrieveMetadata::visibility($path, $exception->getMessage(), $exception);
        }

        return new FileAttributes($path, null, $this->denormalizeVisibility($result->accessControlList?->grant));
    }

    public function mimeType(string $path): FileAttributes
    {
        $metadata = $this->fetchMetadata($path);

        if ($metadata->mimeType() === null) {
            throw UnableToRetrieveMetadata::mimeType($path);
        }

        return $metadata;
    }

    public function lastModified(string $path): FileAttributes
    {
        $metadata = $this->fetchMetadata($path);

        if ($metadata->lastModified() === null) {
            throw UnableToRetrieveMetadata::lastModified($path);
        }

        return $metadata;
    }

    public function fileSize(string $path): FileAttributes
    {
        $metadata = $this->fetchMetadata($path);

        if ($metadata->fileSize() === null) {
            throw UnableToRetrieveMetadata::fileSize($path);
        }

        return $metadata;
    }

    public function listContents(string $path, bool $deep): iterable
    {
        $listPrefix = $path === '' ? $this->prefixer->prefixPath('') : $this->prefixer->prefixDirectoryPath($path);
        $continuationToken = null;

        try {
            do {
                $request = new Models\ListObjectsV2Request($this->configuration->bucket());
                $request->prefix = $listPrefix;
                $request->continuationToken = $continuationToken;
                $request->maxKeys = 1000;

                if (! $deep) {
                    $request->delimiter = '/';
                }

                $result = $this->client->listObjectsV2($request);

                foreach ($result->commonPrefixes ?? [] as $commonPrefix) {
                    if (! is_object($commonPrefix) || $commonPrefix->prefix === null) {
                        continue;
                    }

                    yield new DirectoryAttributes($this->prefixer->stripDirectoryPrefix($commonPrefix->prefix));
                }

                foreach ($result->contents ?? [] as $object) {
                    if (! is_object($object) || $object->key === null || str_ends_with($object->key, '/')) {
                        continue;
                    }

                    yield $this->mapObjectProperties($object);
                }

                $continuationToken = ($result->isTruncated ?? false) ? $result->nextContinuationToken : null;
            } while ($continuationToken !== null);
        } catch (Throwable $exception) {
            throw UnableToListContents::atLocation($path, $deep, $exception);
        }
    }

    public function move(string $source, string $destination, Config $config): void
    {
        try {
            $this->copy($source, $destination, $config);
            $this->delete($source);
        } catch (UnableToCopyFile $exception) {
            throw UnableToMoveFile::fromLocationTo($source, $destination, $exception);
        } catch (Throwable $exception) {
            throw UnableToMoveFile::fromLocationTo($source, $destination, $exception);
        }
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        $request = new Models\CopyObjectRequest(
            $this->configuration->bucket(),
            $this->prefixedPath($destination)
        );
        $request->sourceBucket = $this->configuration->bucket();
        $request->sourceKey = $this->prefixedPath($source);

        if ($visibility = $config->get('visibility')) {
            $request->acl = $this->normalizeVisibility((string) $visibility);
        }

        try {
            $this->client->copyObject($request);
        } catch (Throwable $exception) {
            throw UnableToCopyFile::fromLocationTo($source, $destination, $exception);
        }
    }

    public function checksum(string $path, Config $config): string
    {
        try {
            $result = $this->client->headObject(new Models\HeadObjectRequest(
                $this->configuration->bucket(),
                $this->prefixedPath($path)
            ));
        } catch (Throwable $exception) {
            throw new UnableToProvideChecksum($exception->getMessage(), $path, $exception);
        }

        if (is_string($result->contentMd5) && $result->contentMd5 !== '') {
            $decoded = base64_decode($result->contentMd5, true);

            if ($decoded !== false) {
                return bin2hex($decoded);
            }
        }

        $etag = is_string($result->etag) ? trim($result->etag, '"') : '';

        if ($etag !== '' && preg_match('/^[a-f0-9]{32}$/i', $etag) === 1) {
            return strtolower($etag);
        }

        throw new UnableToProvideChecksum('OSS did not return a Content-MD5 or simple MD5 ETag.', $path);
    }

    public function publicUrl(string $path, Config $config): string
    {
        try {
            return $this->buildPublicUrl($path, $this->queryOptionsFromConfig($config));
        } catch (Throwable $exception) {
            throw UnableToGeneratePublicUrl::dueToError($path, $exception);
        }
    }

    public function getUrl(string $path): string
    {
        return $this->buildPublicUrl($path);
    }

    public function temporaryUrl(string $path, DateTimeInterface $expiresAt, Config $config): string
    {
        $request = new Models\GetObjectRequest($this->configuration->bucket(), $this->prefixedPath($path));
        $this->applyGetObjectOptions($request, $config);

        try {
            $result = $this->client->presign($request, [
                'expiration' => $expiresAt,
            ]);

            if (! is_string($result->url) || $result->url === '') {
                throw new \RuntimeException('Presign did not return a URL.');
            }

            return $result->url;
        } catch (Throwable $exception) {
            throw UnableToGenerateTemporaryUrl::dueToError($path, $exception);
        }
    }

    public function getClient(): Client
    {
        return $this->client->underlying();
    }

    public function getBucket(): string
    {
        return $this->configuration->bucket();
    }

    /**
     * @return array<string, mixed>
     */
    public function getConfig(): array
    {
        return $this->configuration->all();
    }

    public function withClient(OssClientContract $client): self
    {
        $clone = clone $this;
        $clone->client = $client;

        return $clone;
    }

    private function buildPutRequest(string $path, Config $config): Models\PutObjectRequest
    {
        $request = new Models\PutObjectRequest($this->configuration->bucket(), $this->prefixedPath($path));

        if ($visibility = $config->get('visibility')) {
            $request->acl = $this->normalizeVisibility((string) $visibility);
        }

        if ($mimetype = $config->get('mimetype') ?? $config->get('Content-Type')) {
            $request->contentType = (string) $mimetype;
        }

        if (is_array($config->get('metadata'))) {
            $request->metadata = $config->get('metadata');
        }

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    private function requestOptions(Config $config): array
    {
        if (! is_array($config->get('options'))) {
            return [];
        }

        return $config->get('options');
    }

    private function prefixedPath(string $path): string
    {
        return $this->prefixer->prefixPath($path);
    }

    private function fetchMetadata(string $path): FileAttributes
    {
        try {
            $result = $this->client->headObject(new Models\HeadObjectRequest(
                $this->configuration->bucket(),
                $this->prefixedPath($path)
            ));
        } catch (Throwable $exception) {
            if ($this->isNotFound($exception)) {
                throw UnableToRetrieveMetadata::create($path, 'metadata', $exception->getMessage(), $exception);
            }

            throw UnableToRetrieveMetadata::create($path, 'metadata', $exception->getMessage(), $exception);
        }

        return new FileAttributes(
            $path,
            $result->contentLength ?? null,
            null,
            $result->lastModified?->getTimestamp(),
            $result->contentType ?? null,
        );
    }

    private function mapObjectProperties(Models\ObjectProperties $object): FileAttributes
    {
        return new FileAttributes(
            $this->prefixer->stripPrefix((string) $object->key),
            $object->size ?? null,
            null,
            $object->lastModified?->getTimestamp(),
        );
    }

    /**
     * @return iterable<string>
     */
    private function listAllObjects(string $directoryPrefix): iterable
    {
        $continuationToken = null;

        do {
            $request = new Models\ListObjectsV2Request($this->configuration->bucket());
            $request->prefix = $directoryPrefix;
            $request->continuationToken = $continuationToken;
            $request->maxKeys = 1000;

            $result = $this->client->listObjectsV2($request);

            foreach ($result->contents ?? [] as $object) {
                if (is_object($object) && is_string($object->key)) {
                    yield $object->key;
                }
            }

            $continuationToken = ($result->isTruncated ?? false) ? $result->nextContinuationToken : null;
        } while ($continuationToken !== null);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function buildPublicUrl(string $path, array $query = []): string
    {
        $key = $this->encodeObjectKey($this->prefixedPath($path));
        $schema = $this->configuration->schema();

        if ($domain = $this->configuration->publicDomain()) {
            return $this->appendQuery(sprintf('%s://%s/%s', $schema, rtrim($domain, '/'), $key), $query);
        }

        if ($this->configuration->useCname()) {
            $host = $this->configuration->endpointHost();

            return $this->appendQuery(sprintf('%s://%s/%s', $schema, $host, $key), $query);
        }

        if ($this->configuration->usePathStyle()) {
            return $this->appendQuery(sprintf(
                '%s://%s/%s/%s',
                $schema,
                $this->configuration->endpointHost(),
                rawurlencode($this->configuration->bucket()),
                $key
            ), $query);
        }

        return $this->appendQuery(sprintf(
            '%s://%s.%s/%s',
            $schema,
            rawurlencode($this->configuration->bucket()),
            $this->configuration->endpointHost(),
            $key
        ), $query);
    }

    private function encodeObjectKey(string $key): string
    {
        $segments = array_map(rawurlencode(...), array_filter(explode('/', $key), static fn (string $segment): bool => $segment !== ''));

        return implode('/', $segments);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function appendQuery(string $url, array $query): string
    {
        if ($query === []) {
            return $url;
        }

        $separator = str_contains($url, '?') ? '&' : '?';

        return $url.$separator.http_build_query($query);
    }

    /**
     * @return array<string, string>
     */
    private function queryOptionsFromConfig(Config $config): array
    {
        $query = [];

        if ($process = $config->get('x-oss-process') ?? $config->get('x_oss_process')) {
            $query['x-oss-process'] = (string) $process;
        }

        return array_merge($query, is_array($config->get('query')) ? $config->get('query') : []);
    }

    private function applyGetObjectOptions(Models\GetObjectRequest $request, Config $config): void
    {
        if ($process = $config->get('x-oss-process') ?? $config->get('x_oss_process')) {
            $request->process = (string) $process;
        }

        foreach ([
            'response-cache-control' => 'responseCacheControl',
            'response-content-disposition' => 'responseContentDisposition',
            'response-content-encoding' => 'responseContentEncoding',
            'response-content-language' => 'responseContentLanguage',
            'response-content-type' => 'responseContentType',
            'response-expires' => 'responseExpires',
        ] as $configKey => $property) {
            if ($config->get($configKey) !== null) {
                $request->{$property} = (string) $config->get($configKey);
            }
        }
    }

    private function shouldReadFromCdn(): bool
    {
        return $this->configuration->readFromCdn() && $this->configuration->publicDomain() !== null;
    }

    private function normalizeVisibility(string $visibility): string
    {
        return match ($visibility) {
            Visibility::PUBLIC => Models\ObjectACLType::PUBLIC_READ,
            Visibility::PRIVATE => Models\ObjectACLType::PRIVATE,
            default => Models\ObjectACLType::DEFAULT,
        };
    }

    private function denormalizeVisibility(?string $acl): string
    {
        return match ($acl) {
            Models\ObjectACLType::PUBLIC_READ, Models\ObjectACLType::PUBLIC_READ_WRITE => Visibility::PUBLIC,
            default => Visibility::PRIVATE,
        };
    }

    private function isNotFound(Throwable $exception): bool
    {
        $serviceException = $this->serviceException($exception);

        if ($serviceException === null) {
            return false;
        }

        return in_array($serviceException->getErrorCode(), ['NoSuchKey', 'Not Found'], true)
            || $serviceException->getStatusCode() === 404;
    }

    private function serviceException(Throwable $exception): ?ServiceException
    {
        if ($exception instanceof ServiceException) {
            return $exception;
        }

        if ($exception instanceof OperationException && $exception->getPrevious() instanceof ServiceException) {
            return $exception->getPrevious();
        }

        $previous = $exception->getPrevious();

        return $previous instanceof ServiceException ? $previous : null;
    }
}
