# overtrue/flysystem-oss

Flysystem v3 adapter for [Alibaba Cloud OSS](https://www.alibabacloud.com/product/object-storage-service), built on the official [`alibabacloud/oss-v2`](https://github.com/aliyun/alibabacloud-oss-php-sdk-v2) SDK.

## Installation

```bash
composer require overtrue/flysystem-oss
```

## Configuration

```php
use Overtrue\Flysystem\Oss\OssAdapter;
use League\Flysystem\Filesystem;

$adapter = new OssAdapter([
    'access_key_id' => env('OSS_ACCESS_KEY_ID'),
    'access_key_secret' => env('OSS_ACCESS_KEY_SECRET'),
    'security_token' => env('OSS_SECURITY_TOKEN'), // optional STS token
    'bucket' => env('OSS_BUCKET'),
    'region' => env('OSS_REGION', 'cn-hangzhou'),
    'endpoint' => env('OSS_ENDPOINT'), // optional, e.g. oss-cn-hangzhou.aliyuncs.com
    'internal' => (bool) env('OSS_INTERNAL', false),
    'cname' => (bool) env('OSS_CNAME', false),
    'domain' => env('OSS_CDN_DOMAIN'), // optional public URL domain
    'schema' => env('OSS_SCHEMA', 'https'),
    'prefix' => env('OSS_ROOT'), // optional path prefix inside the bucket
    'read_from_cdn' => (bool) env('OSS_READ_FROM_CDN', false),
    'use_path_style' => (bool) env('OSS_USE_PATH_STYLE', false),
    'signature_version' => env('OSS_SIGNATURE_VERSION'), // e.g. v4
    'connect_timeout' => 10.0,
    'read_write_timeout' => 20.0,
]);

$filesystem = new Filesystem($adapter);
```

Aliases are supported for convenience: `access_key`, `secret_key`, `root`, `cdn_domain`, `is_cname`, `use_internal_endpoint`, `ssl`, and `timeout`.

You may also inject a pre-configured SDK client (useful for tests or advanced customization):

```php
$adapter = new OssAdapter($config, $client);
```

## Usage

All Flysystem v3 operations are supported: existence checks, read/write (including streams), metadata, visibility, directory listing (shallow & deep with pagination), move, copy, and delete.

### Public URLs

```php
$url = $filesystem->publicUrl('path/to/file.jpg');
// or
$url = $adapter->getUrl('path/to/file.jpg');

// Image processing
$url = $filesystem->publicUrl('photo.jpg', new League\Flysystem\Config([
    'x-oss-process' => 'image/resize,w_200',
]));
```

### Temporary URLs

```php
use League\Flysystem\Config;

$url = $filesystem->temporaryUrl(
    'private.pdf',
    new DateTimeImmutable('+30 minutes'),
    new Config([
        'response-content-type' => 'application/pdf',
    ])
);
```

### Checksums

When OSS returns `Content-MD5` or a simple MD5 ETag, the adapter implements Flysystem's `ChecksumProvider`:

```php
$md5 = $filesystem->checksum('file.bin');
```

### Accessing the SDK client

```php
$client = $adapter->getClient(); // AlibabaCloud\Oss\V2\Client
$bucket = $adapter->getBucket();
$config = $adapter->getConfig();
```

## Testing

```bash
composer test
composer check-style
composer audit
```

Unit tests mock the OSS SDK client contract and do not require real Alibaba Cloud credentials.

## License

MIT. See [LICENSE](LICENSE).