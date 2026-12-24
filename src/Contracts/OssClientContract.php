<?php

declare(strict_types=1);

namespace Overtrue\Flysystem\Oss\Contracts;

use AlibabaCloud\Oss\V2\Client;
use AlibabaCloud\Oss\V2\Models;

interface OssClientContract
{
    public function underlying(): Client;

    public function putObject(Models\PutObjectRequest $request, array $args = []): Models\PutObjectResult;

    public function getObject(Models\GetObjectRequest $request, array $args = []): Models\GetObjectResult;

    public function headObject(Models\HeadObjectRequest $request, array $args = []): Models\HeadObjectResult;

    public function getObjectMeta(Models\GetObjectMetaRequest $request, array $args = []): Models\GetObjectMetaResult;

    public function deleteObject(Models\DeleteObjectRequest $request, array $args = []): Models\DeleteObjectResult;

    public function deleteMultipleObjects(Models\DeleteMultipleObjectsRequest $request, array $args = []): Models\DeleteMultipleObjectsResult;

    public function copyObject(Models\CopyObjectRequest $request, array $args = []): Models\CopyObjectResult;

    public function putObjectAcl(Models\PutObjectAclRequest $request, array $args = []): Models\PutObjectAclResult;

    public function getObjectAcl(Models\GetObjectAclRequest $request, array $args = []): Models\GetObjectAclResult;

    public function listObjectsV2(Models\ListObjectsV2Request $request, array $args = []): Models\ListObjectsV2Result;

    public function presign(Models\GetObjectRequest|Models\PutObjectRequest|Models\HeadObjectRequest|Models\InitiateMultipartUploadRequest|Models\UploadPartRequest|Models\CompleteMultipartUploadRequest|Models\AbortMultipartUploadRequest $request, array $args = []): Models\PresignResult;

    public function isObjectExist(string $bucket, string $key, ?string $versionId = null, array $args = []): bool;
}
