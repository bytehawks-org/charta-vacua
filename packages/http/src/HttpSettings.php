<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

use ChartaVacua\Kernel\Configuration\ConfigErrorCode;
use ChartaVacua\Kernel\Configuration\Configuration;
use ChartaVacua\Kernel\Configuration\ConfigViolation;
use ChartaVacua\Kernel\Configuration\InvalidConfiguration;
use ChartaVacua\Kernel\Configuration\KernelConfigSchema;

/**
 * Validated HTTP security settings (ADR-025 sections 4 and 8): the keys
 * `http.allowed_origins`, `http.cors.allowed_origins`, `http.trusted_proxies` and `http.api_docs.public`.
 *
 * Origins are exact (`scheme://host[:port]`, lower case); `*` and any pattern are
 * configuration errors. Proxies are IP addresses or CIDR ranges. Violations hold key names and codes only.
 */
final readonly class HttpSettings
{
    /**
     * @param list<string> $allowedOrigins origins accepted by the CSRF Origin check; empty means the origin of the request URI
     * @param list<string> $corsAllowedOrigins origins that may read API responses cross-origin; empty means CORS off
     * @param list<string> $trustedProxies IP addresses or CIDR ranges of reverse proxies
     * @param bool $apiDocsPublic when true, `/api/openapi.json` and `/api/docs` need no authentication (default false: they need `core.api_docs.read`)
     */
    public function __construct(
        public array $allowedOrigins = [],
        public array $corsAllowedOrigins = [],
        public array $trustedProxies = [],
        public bool $apiDocsPublic = false,
    ) {}

    /**
     * @throws InvalidConfiguration
     */
    public static function fromConfiguration(Configuration $config): self
    {
        $violations = [];
        $lists = [];
        foreach ([KernelConfigSchema::HTTP_ALLOWED_ORIGINS, KernelConfigSchema::HTTP_CORS_ALLOWED_ORIGINS] as $key) {
            $lists[$key] = $config->stringList($key);
            foreach ($lists[$key] as $origin) {
                if (!OriginPolicy::isValidOrigin($origin)) {
                    $violations[] = new ConfigViolation(ConfigErrorCode::NotAllowed, $key, $config->source($key));
                    break;
                }
            }
        }
        $proxies = $config->stringList(KernelConfigSchema::HTTP_TRUSTED_PROXIES);
        foreach ($proxies as $entry) {
            if (IpRange::tryParse($entry) === null) {
                $violations[] = new ConfigViolation(ConfigErrorCode::NotAllowed, KernelConfigSchema::HTTP_TRUSTED_PROXIES, $config->source(KernelConfigSchema::HTTP_TRUSTED_PROXIES));
                break;
            }
        }
        if ($violations !== []) {
            throw new InvalidConfiguration($violations);
        }

        return new self($lists[KernelConfigSchema::HTTP_ALLOWED_ORIGINS], $lists[KernelConfigSchema::HTTP_CORS_ALLOWED_ORIGINS], $proxies, $config->bool(KernelConfigSchema::HTTP_API_DOCS_PUBLIC));
    }
}
