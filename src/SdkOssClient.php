<?php

declare(strict_types=1);

namespace Overtrue\Flysystem\Oss;

use AlibabaCloud\Oss\V2\Client;
use AlibabaCloud\Oss\V2\Models;
use Overtrue\Flysystem\Oss\Contracts\OssClientContract;

final class SdkOssClient implements OssClientContract
{
    public function __construct(private readonly Client $client) {}

    public function underlying(): Client
    {
        return $this->client;
    }

    public function putObject(Models\PutObjectRequest $request, array $args = []): Models\PutObjectResult
    {
        return $this->client->putObject($request, $args);
    }

    public function getObject(Models\GetObjectRequest $request, array $args = []): Models\GetObjectResult
    {
        return $this->client->getObject($request, $args);
    }

    public function headObject(Models\HeadObjectRequest $request, array $args = []): Models\HeadObjectResult
    {
        return $this->client->headObject($request, $args);
    }

    public function getObjectMeta(Models\GetObjectMetaRequest $request, array $args = []): Models\GetObjectMetaResult
    {
        return $this->client->getObjectMeta($request, $args);
    }

    public function deleteObject(Models\DeleteObjectRequest $request, array $args = []): Models\DeleteObjectResult
    {
        return $this->client->deleteObject($request, $args);
    }

    public function deleteMultipleObjects(Models\DeleteMultipleObjectsRequest $request, array $args = []): Models\DeleteMultipleObjectsResult
    {
        return $this->client->deleteMultipleObjects($request, $args);
    }

    public function copyObject(Models\CopyObjectRequest $request, array $args = []): Models\CopyObjectResult
    {
        return $this->client->copyObject($request, $args);
    }

    public function putObjectAcl(Models\PutObjectAclRequest $request, array $args = []): Models\PutObjectAclResult
    {
        return $this->client->putObjectAcl($request, $args);
    }

    public function getObjectAcl(Models\GetObjectAclRequest $request, array $args = []): Models\GetObjectAclResult
    {
        return $this->client->getObjectAcl($request, $args);
    }

    public function listObjectsV2(Models\ListObjectsV2Request $request, array $args = []): Models\ListObjectsV2Result
    {
        return $this->client->listObjectsV2($request, $args);
    }

    public function presign(
        Models\GetObjectRequest|Models\PutObjectRequest|Models\HeadObjectRequest|Models\InitiateMultipartUploadRequest|Models\UploadPartRequest|Models\CompleteMultipartUploadRequest|Models\AbortMultipartUploadRequest $request,
        array $args = []
    ): Models\PresignResult {
        return $this->client->presign($request, $args);
    }

    public function isObjectExist(string $bucket, string $key, ?string $versionId = null, array $args = []): bool
    {
        return $this->client->isObjectExist($bucket, $key, $versionId, $args);
    }
}
