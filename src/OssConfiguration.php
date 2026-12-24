<?php

declare(strict_types=1);

namespace Overtrue\Flysystem\Oss;

use AlibabaCloud\Oss\V2\Config as SdkConfig;
use AlibabaCloud\Oss\V2\Credentials\StaticCredentialsProvider;
use InvalidArgumentException;

final class OssConfiguration
{
    private const DEFAULTS = [
        'bucket' => null,
        'region' => 'cn-hangzhou',
        'endpoint' => null,
        'internal' => false,
        'use_internal_endpoint' => false,
        'security_token' => null,
        'cname' => false,
        'is_cname' => false,
        'domain' => null,
        'cdn_domain' => null,
        'schema' => 'https',
        'ssl' => true,
        'prefix' => '',
        'root' => '',
        'read_from_cdn' => false,
        'connect_timeout' => null,
        'read_write_timeout' => null,
        'timeout' => null,
        'use_path_style' => false,
        'signature_version' => null,
    ];

    /** @var array<string, mixed> */
    private array $config;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config)
    {
        $this->config = $this->normalize($config);
        $this->assertRequiredKeys();
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->config;
    }

    public function bucket(): string
    {
        return (string) $this->config['bucket'];
    }

    public function region(): string
    {
        return (string) $this->config['region'];
    }

    public function prefix(): string
    {
        return (string) $this->config['prefix'];
    }

    public function publicDomain(): ?string
    {
        $domain = $this->config['domain'] ?? $this->config['cdn_domain'];

        return is_string($domain) && $domain !== '' ? $domain : null;
    }

    public function schema(): string
    {
        $schema = (string) $this->config['schema'];

        return in_array($schema, ['http', 'https'], true) ? $schema : 'https';
    }

    public function useCname(): bool
    {
        return (bool) ($this->config['cname'] ?? $this->config['is_cname']);
    }

    public function usePathStyle(): bool
    {
        return (bool) $this->config['use_path_style'];
    }

    public function readFromCdn(): bool
    {
        return (bool) $this->config['read_from_cdn'];
    }

    public function useSsl(): bool
    {
        if (array_key_exists('ssl', $this->config)) {
            return (bool) $this->config['ssl'];
        }

        return $this->schema() === 'https';
    }

    public function endpointHost(): string
    {
        if (is_string($this->config['endpoint']) && $this->config['endpoint'] !== '') {
            return $this->stripScheme((string) $this->config['endpoint']);
        }

        $region = $this->region();
        $internal = (bool) ($this->config['internal'] || $this->config['use_internal_endpoint']);
        $suffix = $internal ? '-internal' : '';

        return sprintf('oss-%s%s.aliyuncs.com', $region, $suffix);
    }

    public function buildSdkConfig(): SdkConfig
    {
        $sdkConfig = SdkConfig::loadDefault();
        $sdkConfig->setRegion($this->region());
        $sdkConfig->setCredentialsProvider(new StaticCredentialsProvider(
            (string) $this->config['access_key_id'],
            (string) $this->config['access_key_secret'],
            $this->config['security_token'] !== null ? (string) $this->config['security_token'] : null,
        ));

        if ($this->config['endpoint']) {
            $sdkConfig->setEndpoint($this->stripScheme((string) $this->config['endpoint']));
        }

        if ($this->config['signature_version']) {
            $sdkConfig->setSignatureVersion((string) $this->config['signature_version']);
        }

        $sdkConfig->setDisableSSL(! $this->useSsl());
        $sdkConfig->setUseCname($this->useCname());
        $sdkConfig->setUsePathStyle($this->usePathStyle());
        $sdkConfig->setUseInternalEndpoint((bool) ($this->config['internal'] || $this->config['use_internal_endpoint']));

        if ($this->config['connect_timeout'] !== null) {
            $sdkConfig->setConnectTimeout((float) $this->config['connect_timeout']);
        }

        $timeout = $this->config['read_write_timeout'] ?? $this->config['timeout'];
        if ($timeout !== null) {
            $sdkConfig->setReadwriteTimeout((float) $timeout);
        }

        return $sdkConfig;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function normalize(array $config): array
    {
        $config = array_merge(self::DEFAULTS, $config);

        if (! empty($config['access_key']) && empty($config['access_key_id'])) {
            $config['access_key_id'] = $config['access_key'];
        }

        if (! empty($config['secret_key']) && empty($config['access_key_secret'])) {
            $config['access_key_secret'] = $config['secret_key'];
        }

        if (! empty($config['root']) && empty($config['prefix'])) {
            $config['prefix'] = $config['root'];
        }

        if (! empty($config['cdn_domain']) && empty($config['domain'])) {
            $config['domain'] = $config['cdn_domain'];
        }

        if (isset($config['is_cname'])) {
            $config['cname'] = (bool) $config['is_cname'];
        }

        if (isset($config['use_internal_endpoint'])) {
            $config['internal'] = (bool) $config['use_internal_endpoint'];
        }

        if (array_key_exists('ssl', $config)) {
            $config['schema'] = $config['ssl'] ? 'https' : 'http';
        }

        return $config;
    }

    private function assertRequiredKeys(): void
    {
        foreach (['access_key_id', 'access_key_secret', 'bucket', 'region'] as $key) {
            if (empty($this->config[$key])) {
                throw new InvalidArgumentException(sprintf('Missing required OSS config value: %s', $key));
            }
        }
    }

    private function stripScheme(string $endpoint): string
    {
        return preg_replace('#^https?://#i', '', rtrim($endpoint, '/')) ?? $endpoint;
    }
}
