<?php

declare(strict_types=1);

namespace Overtrue\Flysystem\Oss\Tests;

use AlibabaCloud\Oss\V2\Client;
use AlibabaCloud\Oss\V2\Exception\OperationException;
use AlibabaCloud\Oss\V2\Exception\ServiceException;
use AlibabaCloud\Oss\V2\Models;
use DateTimeImmutable;
use GuzzleHttp\Psr7\Utils as Psr7Utils;
use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\UnableToCheckFileExistence;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToGenerateTemporaryUrl;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToProvideChecksum;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\Visibility;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Overtrue\Flysystem\Oss\Contracts\OssClientContract;
use Overtrue\Flysystem\Oss\OssAdapter;
use Overtrue\Flysystem\Oss\OssConfiguration;
use Overtrue\Flysystem\Oss\SdkOssClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OssAdapterTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function baseConfig(array $overrides = []): array
    {
        return array_merge([
            'access_key_id' => 'ak',
            'access_key_secret' => 'sk',
            'bucket' => 'bucket',
            'region' => 'cn-hangzhou',
        ], $overrides);
    }

    private function adapter(array $configOverrides = [], ?OssClientContract $client = null): OssAdapter
    {
        $client ??= Mockery::mock(OssClientContract::class);

        return (new OssAdapter($this->baseConfig($configOverrides)))->withClient($client);
    }

    public function test_configuration_aliases_and_sdk_config(): void
    {
        $configuration = new OssConfiguration([
            'access_key' => 'ak-alias',
            'secret_key' => 'sk-alias',
            'bucket' => 'my-bucket',
            'region' => 'cn-shanghai',
            'root' => 'uploads',
            'cdn_domain' => 'cdn.example.com',
            'is_cname' => true,
            'use_internal_endpoint' => true,
            'security_token' => 'token',
            'ssl' => false,
        ]);

        $this->assertSame('uploads', $configuration->prefix());
        $this->assertSame('cdn.example.com', $configuration->publicDomain());
        $this->assertTrue($configuration->useCname());
        $this->assertSame('http', $configuration->schema());

        $sdk = $configuration->buildSdkConfig();
        $this->assertSame('cn-shanghai', $sdk->getRegion());
        $this->assertTrue($sdk->getDisableSSL());
        $this->assertTrue($sdk->getUseCname());
        $this->assertTrue($sdk->getUseInternalEndpoint());
    }

    public function test_file_exists(): void
    {
        $client = Mockery::mock(OssClientContract::class);
        $client->shouldReceive('isObjectExist')->once()->with('bucket', 'uploads/foo.txt')->andReturn(true);
        $client->shouldReceive('isObjectExist')->once()->with('bucket', 'uploads/missing.txt')->andReturn(false);

        $adapter = $this->adapter(['prefix' => 'uploads'], $client);

        $this->assertTrue($adapter->fileExists('foo.txt'));
        $this->assertFalse($adapter->fileExists('missing.txt'));
    }

    public function test_file_exists_wraps_failures(): void
    {
        $client = Mockery::mock(OssClientContract::class);
        $client->shouldReceive('isObjectExist')->once()->andThrow($this->serviceException(500, 'InternalError'));

        $adapter = $this->adapter([], $client);

        $this->expectException(UnableToCheckFileExistence::class);
        $adapter->fileExists('foo.txt');
    }

    public function test_directory_exists_uses_placeholder_or_children(): void
    {
        $client = Mockery::mock(OssClientContract::class);
        $client->shouldReceive('isObjectExist')->times(2)->andReturn(false, false);

        $listResult = new Models\ListObjectsV2Result(
            commonPrefixes: [new Models\CommonPrefix('nested/')]
        );

        $client->shouldReceive('listObjectsV2')->once()->andReturn($listResult);

        $adapter = $this->adapter([], $client);
        $this->assertTrue($adapter->directoryExists('nested'));
    }

    public function test_write_applies_visibility_on_upload(): void
    {
        $client = Mockery::mock(OssClientContract::class);
        $client->shouldReceive('putObject')->once()->with(
            Mockery::on(function (Models\PutObjectRequest $request): bool {
                return $request->acl === Models\ObjectACLType::PUBLIC_READ;
            }),
            []
        )->andReturn(new Models\PutObjectResult);

        $adapter = $this->adapter([], $client);
        $adapter->write('a.txt', 'payload', new Config(['visibility' => Visibility::PUBLIC]));
    }

    public function test_write_failure(): void
    {
        $client = Mockery::mock(OssClientContract::class);
        $client->shouldReceive('putObject')->once()->andThrow(new \RuntimeException('boom'));

        $adapter = $this->adapter([], $client);

        $this->expectException(UnableToWriteFile::class);
        $adapter->write('a.txt', 'payload', new Config);
    }

    public function test_write_stream(): void
    {
        $client = Mockery::mock(OssClientContract::class);
        $client->shouldReceive('putObject')->once()->andReturn(new Models\PutObjectResult);

        $adapter = $this->adapter([], $client);
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, 'stream-data');
        rewind($stream);

        $adapter->writeStream('stream.txt', $stream, new Config);
    }

    public function test_read_via_sdk(): void
    {
        $client = Mockery::mock(OssClientContract::class);
        $result = new Models\GetObjectResult(body: Psr7Utils::streamFor('hello'));
        $client->shouldReceive('getObject')->once()->andReturn($result);

        $adapter = $this->adapter([], $client);
        $this->assertSame('hello', $adapter->read('foo.txt'));
    }

    public function test_read_failure(): void
    {
        $client = Mockery::mock(OssClientContract::class);
        $client->shouldReceive('getObject')->once()->andThrow(new OperationException('getObject', $this->serviceException(404, 'NoSuchKey')));

        $adapter = $this->adapter([], $client);

        $this->expectException(UnableToReadFile::class);
        $adapter->read('missing.txt');
    }

    public function test_read_stream(): void
    {
        $client = Mockery::mock(OssClientContract::class);
        $result = new Models\GetObjectResult(body: Psr7Utils::streamFor('abc'));
        $client->shouldReceive('getObject')->once()->with(Mockery::type(Models\GetObjectRequest::class), ['request_options' => ['stream' => true]])->andReturn($result);

        $adapter = $this->adapter([], $client);
        $stream = $adapter->readStream('foo.txt');
        $this->assertIsResource($stream);
        $this->assertSame('abc', stream_get_contents($stream));
    }

    public function test_delete(): void
    {
        $client = Mockery::mock(OssClientContract::class);
        $client->shouldReceive('deleteObject')->once()->andReturn(new Models\DeleteObjectResult);
        $client->shouldReceive('deleteObject')->once()->andThrow(new \RuntimeException('fail'));

        $adapter = $this->adapter([], $client);
        $adapter->delete('a.txt');

        $this->expectException(UnableToDeleteFile::class);
        $adapter->delete('b.txt');
    }

    public function test_delete_directory_paginates(): void
    {
        $client = Mockery::mock(OssClientContract::class);
        $first = new Models\ListObjectsV2Result(
            isTruncated: true,
            nextContinuationToken: 'token-2',
            contents: [new Models\ObjectProperties('dir/a.txt')]
        );
        $second = new Models\ListObjectsV2Result(
            contents: [new Models\ObjectProperties('dir/b.txt')]
        );

        $client->shouldReceive('listObjectsV2')->twice()->andReturn($first, $second);
        $client->shouldReceive('deleteObject')->twice()->andReturn(new Models\DeleteObjectResult);

        $adapter = $this->adapter([], $client);
        $adapter->deleteDirectory('dir');
    }

    public function test_delete_directory_failure(): void
    {
        $client = Mockery::mock(OssClientContract::class);
        $client->shouldReceive('listObjectsV2')->once()->andThrow(new \RuntimeException('list failed'));

        $adapter = $this->adapter([], $client);

        $this->expectException(UnableToDeleteDirectory::class);
        $adapter->deleteDirectory('dir');
    }

    public function test_create_directory(): void
    {
        $client = Mockery::mock(OssClientContract::class);
        $client->shouldReceive('putObject')->once()->with(
            Mockery::on(function (Models\PutObjectRequest $request): bool {
                return str_ends_with((string) $request->key, 'nested/');
            }),
            []
        )->andReturn(new Models\PutObjectResult);

        $adapter = $this->adapter([], $client);
        $adapter->createDirectory('nested', new Config);
    }

    public function test_visibility_round_trip(): void
    {
        $client = Mockery::mock(OssClientContract::class);
        $client->shouldReceive('getObjectAcl')->once()->andReturn(new Models\GetObjectAclResult(
            accessControlList: new Models\AccessControlList(Models\ObjectACLType::PUBLIC_READ)
        ));

        $adapter = $this->adapter([], $client);
        $attributes = $adapter->visibility('public.txt');
        $this->assertSame(Visibility::PUBLIC, $attributes->visibility());

        $client = Mockery::mock(OssClientContract::class);
        $client->shouldReceive('putObjectAcl')->once()->andThrow(new \RuntimeException('denied'));
        $adapter = $this->adapter([], $client);

        $this->expectException(UnableToSetVisibility::class);
        $adapter->setVisibility('x.txt', Visibility::PRIVATE);
    }

    public function test_metadata(): void
    {
        $metadata = new Models\HeadObjectResult(
            contentLength: 12,
            contentType: 'text/plain',
            lastModified: new \DateTime('2024-01-01T00:00:00Z')
        );

        $client = Mockery::mock(OssClientContract::class);
        $client->shouldReceive('headObject')->times(3)->andReturn($metadata);
        $client->shouldReceive('headObject')->once()->andReturn(new Models\HeadObjectResult);

        $adapter = $this->adapter([], $client);

        $this->assertSame(12, $adapter->fileSize('a.txt')->fileSize());
        $this->assertSame('text/plain', $adapter->mimeType('a.txt')->mimeType());
        $this->assertSame(1704067200, $adapter->lastModified('a.txt')->lastModified());

        $this->expectException(UnableToRetrieveMetadata::class);
        $adapter->mimeType('missing.txt');
    }

    public function test_list_contents_shallow_and_deep(): void
    {
        $client = Mockery::mock(OssClientContract::class);
        $shallow = new Models\ListObjectsV2Result(
            commonPrefixes: [new Models\CommonPrefix('photos/cat/')],
            contents: [new Models\ObjectProperties('photos/cat.jpg', size: 5, lastModified: new \DateTime('@100'))]
        );
        $client->shouldReceive('listObjectsV2')->once()->with(Mockery::on(function (Models\ListObjectsV2Request $request): bool {
            return $request->delimiter === '/' && $request->prefix === 'photos/';
        }))->andReturn($shallow);

        $adapter = $this->adapter([], $client);
        $items = iterator_to_array($adapter->listContents('photos', false));

        $this->assertInstanceOf(DirectoryAttributes::class, $items[0]);
        $this->assertSame('photos/cat', $items[0]->path());
        $this->assertInstanceOf(FileAttributes::class, $items[1]);
        $this->assertSame('photos/cat.jpg', $items[1]->path());
    }

    public function test_list_contents_pagination(): void
    {
        $client = Mockery::mock(OssClientContract::class);
        $page1 = new Models\ListObjectsV2Result(isTruncated: true, nextContinuationToken: 'next', contents: [new Models\ObjectProperties('a.txt')]);
        $page2 = new Models\ListObjectsV2Result(contents: [new Models\ObjectProperties('b.txt')]);

        $client->shouldReceive('listObjectsV2')->twice()->andReturn($page1, $page2);

        $adapter = $this->adapter([], $client);
        $paths = array_map(static fn ($item) => $item->path(), iterator_to_array($adapter->listContents('', true)));

        $this->assertSame(['a.txt', 'b.txt'], $paths);
    }

    public function test_list_contents_failure(): void
    {
        $client = Mockery::mock(OssClientContract::class);
        $client->shouldReceive('listObjectsV2')->once()->andThrow(new \RuntimeException('nope'));

        $adapter = $this->adapter([], $client);

        $this->expectException(UnableToListContents::class);
        iterator_to_array($adapter->listContents('x', true));
    }

    public function test_copy_and_move(): void
    {
        $client = Mockery::mock(OssClientContract::class);
        $client->shouldReceive('copyObject')->once()->andReturn(new Models\CopyObjectResult);
        $client->shouldReceive('deleteObject')->once()->andReturn(new Models\DeleteObjectResult);

        $adapter = $this->adapter([], $client);
        $adapter->move('src.txt', 'dst.txt', new Config);

        $client = Mockery::mock(OssClientContract::class);
        $client->shouldReceive('copyObject')->once()->andThrow(new \RuntimeException('copy failed'));
        $adapter = $this->adapter([], $client);

        $this->expectException(UnableToCopyFile::class);
        $adapter->copy('src.txt', 'dst.txt', new Config);

        $client = Mockery::mock(OssClientContract::class);
        $client->shouldReceive('copyObject')->once()->andReturn(new Models\CopyObjectResult);
        $client->shouldReceive('deleteObject')->once()->andThrow(new \RuntimeException('delete failed'));
        $adapter = $this->adapter([], $client);

        $this->expectException(UnableToMoveFile::class);
        $adapter->move('src.txt', 'dst.txt', new Config);
    }

    #[DataProvider('publicUrlProvider')]
    public function test_public_urls(array $config, string $path, string $expected): void
    {
        $client = Mockery::mock(OssClientContract::class);
        $adapter = $this->adapter($config, $client);

        $this->assertSame($expected, $adapter->getUrl($path));
        $this->assertSame($expected.'?x-oss-process=image%2Fresize%2Cw_100', $adapter->publicUrl($path, new Config([
            'x-oss-process' => 'image/resize,w_100',
        ])));
    }

    public static function publicUrlProvider(): array
    {
        return [
            'default virtual host' => [[], 'foo/bar.txt', 'https://bucket.oss-cn-hangzhou.aliyuncs.com/foo/bar.txt'],
            'custom domain' => [['domain' => 'cdn.test'], 'a.png', 'https://cdn.test/a.png'],
            'path style' => [['use_path_style' => true], 'a/b.txt', 'https://oss-cn-hangzhou.aliyuncs.com/bucket/a/b.txt'],
            'prefix' => [['prefix' => 'uploads'], 'x.txt', 'https://bucket.oss-cn-hangzhou.aliyuncs.com/uploads/x.txt'],
        ];
    }

    public function test_temporary_url(): void
    {
        $client = Mockery::mock(OssClientContract::class);
        $presign = new Models\PresignResult(url: 'https://signed.example/object');
        $client->shouldReceive('presign')->once()->with(
            Mockery::on(function (Models\GetObjectRequest $request): bool {
                return $request->process === 'image/resize,w_200'
                    && $request->responseContentType === 'image/jpeg';
            }),
            Mockery::type('array')
        )->andReturn($presign);

        $adapter = $this->adapter([], $client);
        $url = $adapter->temporaryUrl('img.jpg', new DateTimeImmutable('+1 hour'), new Config([
            'x-oss-process' => 'image/resize,w_200',
            'response-content-type' => 'image/jpeg',
        ]));

        $this->assertSame('https://signed.example/object', $url);
    }

    public function test_temporary_url_failure(): void
    {
        $client = Mockery::mock(OssClientContract::class);
        $client->shouldReceive('presign')->once()->andThrow(new \RuntimeException('presign failed'));

        $adapter = $this->adapter([], $client);

        $this->expectException(UnableToGenerateTemporaryUrl::class);
        $adapter->temporaryUrl('x.txt', new DateTimeImmutable('+1 hour'), new Config);
    }

    public function test_checksum_from_content_md5_and_etag(): void
    {
        $client = Mockery::mock(OssClientContract::class);
        $client->shouldReceive('headObject')->once()->andReturn(new Models\HeadObjectResult(
            contentMd5: base64_encode(hex2bin('d41d8cd98f00b204e9800998ecf8427e'))
        ));
        $client->shouldReceive('headObject')->once()->andReturn(new Models\HeadObjectResult(etag: '"d41d8cd98f00b204e9800998ecf8427e"'));

        $adapter = $this->adapter([], $client);
        $this->assertSame('d41d8cd98f00b204e9800998ecf8427e', $adapter->checksum('empty.txt', new Config));
        $this->assertSame('d41d8cd98f00b204e9800998ecf8427e', $adapter->checksum('etag.txt', new Config));
    }

    public function test_checksum_failure(): void
    {
        $client = Mockery::mock(OssClientContract::class);
        $client->shouldReceive('headObject')->once()->andReturn(new Models\HeadObjectResult(etag: '"multipart-etag"'));

        $adapter = $this->adapter([], $client);

        $this->expectException(UnableToProvideChecksum::class);
        $adapter->checksum('big.bin', new Config);
    }

    public function test_getters_and_client_injection(): void
    {
        $sdkClient = new Client((new OssConfiguration($this->baseConfig()))->buildSdkConfig());
        $adapter = new OssAdapter($this->baseConfig(), $sdkClient);

        $this->assertSame('bucket', $adapter->getBucket());
        $this->assertSame($sdkClient, $adapter->getClient());
        $this->assertSame('bucket', $adapter->getConfig()['bucket']);

        $wrapped = new SdkOssClient($sdkClient);
        $this->assertSame($sdkClient, $adapter->withClient($wrapped)->getClient());
    }

    private function serviceException(int $status, string $code): ServiceException
    {
        return new ServiceException([
            'status_code' => $status,
            'code' => $code,
            'message' => $code,
            'request_id' => 'req',
            'headers' => ['Date' => gmdate('D, d M Y H:i:s \G\M\T')],
            'request_target' => '/bucket/key',
        ]);
    }
}
