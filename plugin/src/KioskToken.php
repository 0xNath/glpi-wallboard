<?php

declare(strict_types=1);

/**
 * Scoped read-only Kiosk Token for unattended TV wallboards.
 *
 * Features:
 * - HMAC-SHA256 signed payload (constant-time verification via hash_equals)
 * - Strict expiration timestamp
 * - Entity scope allowlist (and optional group scope)
 * - IPv4 / IPv6 + CIDR allowlist enforcement
 * - Instant invalidation via generation counter rotation
 *
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Wallboard;

final class KioskToken
{
    private const VERSION = 1;

    private string $signingSecret;
    private int $currentGeneration;
    /** @var string[] */
    private array $ipAllowlist;
    /** @var callable(): int */
    private $clock;

    /**
     * @param string               $signingSecret
     * @param int                  $currentGeneration
     * @param string[]             $ipAllowlist
     * @param callable(): int|null $clock
     */
    public function __construct(
        string $signingSecret,
        int $currentGeneration = 1,
        array $ipAllowlist = [],
        ?callable $clock = null
    ) {
        if (strlen($signingSecret) < 16) {
            throw new \RuntimeException('Kiosk signing secret must be at least 16 bytes.');
        }
        $this->signingSecret = $signingSecret;
        $this->currentGeneration = max(1, $currentGeneration);
        $this->ipAllowlist = $ipAllowlist;
        $this->clock = $clock ?? static fn (): int => time();
    }

    public static function fromConfig(Config $config, ?callable $clock = null): self
    {
        return new self(
            $config->getKioskSigningSecret(),
            $config->getKioskGeneration(),
            $config->getIpAllowlist(),
            $clock
        );
    }

    /**
     * Issue a signed read-only kiosk token scoped to specific entity IDs.
     *
     * @param int[]  $entityIds
     * @param int    $ttlSeconds
     * @param int[]  $groupIds
     * @param string $label
     */
    public function issue(array $entityIds, int $ttlSeconds = 86400, array $groupIds = [], string $label = 'tv'): string
    {
        $entities = array_values(array_unique(array_map('intval', $entityIds)));
        sort($entities, SORT_NUMERIC);
        if ($entities === []) {
            throw new \InvalidArgumentException('At least one entity ID is required for a kiosk token.');
        }
        if ($ttlSeconds <= 0) {
            throw new \InvalidArgumentException('Kiosk token TTL must be positive.');
        }

        $groups = array_values(array_unique(array_filter(
            array_map('intval', $groupIds),
            static fn (int $g): bool => $g > 0
        )));
        sort($groups, SORT_NUMERIC);

        $now = ($this->clock)();
        $payload = [
            'v'        => self::VERSION,
            'gen'      => $this->currentGeneration,
            'iat'      => $now,
            'exp'      => $now + $ttlSeconds,
            'entities' => $entities,
            'groups'   => $groups,
            'label'    => substr(preg_replace('/[^a-zA-Z0-9._-]/', '', $label) ?? 'tv', 0, 32),
            'scope'    => 'wallboard:read',
        ];

        $encodedPayload = self::base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
        $sig = hash_hmac('sha256', $encodedPayload, $this->signingSecret, true);

        return $encodedPayload . '.' . self::base64UrlEncode($sig);
    }

    /**
     * Verify a kiosk token's signature, generation, expiration, and client IP allowlist.
     *
     * Returns the decoded claims array on success, or null on any failure.
     *
     * @return array<string, mixed>|null
     */
    public function verify(string $token, string $clientIp): ?array
    {
        if ($token === '' || !str_contains($token, '.')) {
            return null;
        }

        if (!$this->isIpAllowed($clientIp)) {
            return null;
        }

        $parts = explode('.', $token, 3);
        if (count($parts) !== 2) {
            return null;
        }

        [$encodedPayload, $encodedSig] = $parts;
        $sig = self::base64UrlDecode($encodedSig);
        if ($sig === null) {
            return null;
        }

        $expectedSig = hash_hmac('sha256', $encodedPayload, $this->signingSecret, true);
        if (!hash_equals($expectedSig, $sig)) {
            return null;
        }

        $rawJson = self::base64UrlDecode($encodedPayload);
        if ($rawJson === null) {
            return null;
        }

        $claims = json_decode($rawJson, true);
        if (!is_array($claims)) {
            return null;
        }

        if (($claims['v'] ?? null) !== self::VERSION) {
            return null;
        }
        if (($claims['scope'] ?? null) !== 'wallboard:read') {
            return null;
        }
        if ((int) ($claims['gen'] ?? 0) !== $this->currentGeneration) {
            return null;
        }

        $now = ($this->clock)();
        if ((int) ($claims['exp'] ?? 0) <= $now) {
            return null;
        }

        if (!isset($claims['entities']) || !is_array($claims['entities']) || $claims['entities'] === []) {
            return null;
        }

        return $claims;
    }

    /**
     * Check whether $clientIp matches at least one entry in the IP/CIDR allowlist.
     * An empty allowlist denies all kiosk access (fail-closed).
     */
    public function isIpAllowed(string $clientIp): bool
    {
        $clientBin = @inet_pton(trim($clientIp));
        if ($clientBin === false || $this->ipAllowlist === []) {
            return false;
        }

        foreach ($this->ipAllowlist as $entry) {
            if (self::ipMatchesCidr($clientBin, $entry)) {
                return true;
            }
        }

        return false;
    }

    private static function ipMatchesCidr(string $clientBin, string $entry): bool
    {
        $entry = trim($entry);
        if ($entry === '') {
            return false;
        }

        if (!str_contains($entry, '/')) {
            $entryBin = @inet_pton($entry);
            return $entryBin !== false && $entryBin === $clientBin;
        }

        [$subnet, $prefixStr] = explode('/', $entry, 2);
        if (!ctype_digit($prefixStr)) {
            return false;
        }

        $subnetBin = @inet_pton($subnet);
        if ($subnetBin === false || strlen($subnetBin) !== strlen($clientBin)) {
            return false;
        }

        $prefixLen = (int) $prefixStr;
        $maxBits = strlen($subnetBin) * 8;
        if ($prefixLen < 0 || $prefixLen > $maxBits) {
            return false;
        }

        $fullBytes = intdiv($prefixLen, 8);
        $remainingBits = $prefixLen % 8;

        if ($fullBytes > 0 && substr($clientBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
            return false;
        }

        if ($remainingBits > 0) {
            $mask = (0xFF << (8 - $remainingBits)) & 0xFF;
            if ((ord($clientBin[$fullBytes]) & $mask) !== (ord($subnetBin[$fullBytes]) & $mask)) {
                return false;
            }
        }

        return true;
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $data): ?string
    {
        $remainder = strlen($data) % 4;
        if ($remainder !== 0) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);
        return is_string($decoded) ? $decoded : null;
    }
}
