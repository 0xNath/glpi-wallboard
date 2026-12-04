<?php

declare(strict_types=1);

/**
 * Dual-key zero-downtime Kiosk Token Manager for glpi-wallboard.
 *
 * Features:
 * - Dual-key HMAC-SHA256 rotation (`current_secret` + `previous_secret` grace window)
 *   so TV screens never black out mid-shift during secret rotation.
 * - Constant-time signature verification via `hash_equals`.
 * - Scoped claims: `jti`, `preset` (strict allowlist), `entity_ids`, `group_ids`,
 *   `expires_at`, `label`, and `revoked_jti` revocation list.
 * - IPv4/IPv6 exact & CIDR allowlist enforcement (fail-closed).
 *
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Wallboard;

final class KioskTokenManager
{
    public const VERSION = 2;

    private string $currentSecret;
    private string $previousSecret;
    private int $graceUntil;
    /** @var string[] */
    private array $ipAllowlist;
    /** @var array<string, true> */
    private array $revokedJtis;
    /** @var callable(): int */
    private $clock;

    /**
     * @param string               $currentSecret
     * @param string               $previousSecret
     * @param int                  $graceUntil     Unix timestamp until which previousSecret is accepted (0 = disabled)
     * @param string[]             $ipAllowlist
     * @param string[]             $revokedJtis
     * @param callable(): int|null $clock
     */
    public function __construct(
        string $currentSecret,
        string $previousSecret = '',
        int $graceUntil = 0,
        array $ipAllowlist = [],
        array $revokedJtis = [],
        ?callable $clock = null
    ) {
        if (strlen($currentSecret) < 16) {
            throw new \RuntimeException('Kiosk current signing secret must be at least 16 bytes.');
        }
        $this->currentSecret = $currentSecret;
        $this->previousSecret = strlen($previousSecret) >= 16 ? $previousSecret : '';
        $this->graceUntil = max(0, $graceUntil);
        $this->ipAllowlist = $ipAllowlist;
        $this->revokedJtis = [];
        foreach ($revokedJtis as $jti) {
            $clean = trim($jti);
            if ($clean !== '') {
                $this->revokedJtis[$clean] = true;
            }
        }
        $this->clock = $clock ?? static fn (): int => time();
    }

    public static function fromConfig(Config $config, ?callable $clock = null): self
    {
        return new self(
            $config->getKioskSigningSecret(),
            $config->getKioskPreviousSigningSecret(),
            $config->getKioskRotationGraceUntil(),
            $config->getIpAllowlist(),
            $config->getRevokedJtis(),
            $clock
        );
    }

    /**
     * Rotate the signing secret with a zero-downtime grace window for the previous key.
     *
     * @return array{current_secret: string, previous_secret: string, grace_until: int}
     */
    public function rotateSecret(?string $newSecret = null, int $graceSeconds = 3600): array
    {
        if ($graceSeconds < 0) {
            throw new \InvalidArgumentException('Grace window must be non-negative.');
        }
        $next = $newSecret ?? bin2hex(random_bytes(32));
        if (strlen($next) < 16) {
            throw new \InvalidArgumentException('New signing secret must be at least 16 bytes.');
        }

        $now = ($this->clock)();
        $this->previousSecret = $this->currentSecret;
        $this->currentSecret = $next;
        $this->graceUntil = $graceSeconds > 0 ? ($now + $graceSeconds) : 0;

        return [
            'current_secret'  => $this->currentSecret,
            'previous_secret' => $this->previousSecret,
            'grace_until'     => $this->graceUntil,
        ];
    }

    public function revokeJti(string $jti): void
    {
        $clean = trim($jti);
        if ($clean !== '') {
            $this->revokedJtis[$clean] = true;
        }
    }

    public function isRevoked(string $jti): bool
    {
        return isset($this->revokedJtis[$jti]);
    }

    /**
     * @return string[]
     */
    public function getRevokedJtis(): array
    {
        return array_keys($this->revokedJtis);
    }

    /**
     * Issue a signed v2 kiosk token with scoped preset, entity_ids, expiry, label, and jti.
     *
     * @param int[]  $entityIds
     * @param string $preset
     * @param int    $ttlSeconds
     * @param string $label
     * @param int[]  $groupIds
     * @param string|null $jti
     */
    public function issue(
        array $entityIds,
        string $preset = LayoutPreset::DEFAULT_PRESET,
        int $ttlSeconds = 86400,
        string $label = 'tv',
        array $groupIds = [],
        ?string $jti = null
    ): string {
        if (!LayoutPreset::isValid($preset)) {
            throw new \InvalidArgumentException("Invalid layout preset claim: {$preset}");
        }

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
        $tokenJti = $jti !== null && trim($jti) !== '' ? substr(preg_replace('/[^a-zA-Z0-9._-]/', '', $jti) ?? '', 0, 48) : bin2hex(random_bytes(12));
        if ($tokenJti === '') {
            $tokenJti = bin2hex(random_bytes(12));
        }

        $payload = [
            'v'          => self::VERSION,
            'jti'        => $tokenJti,
            'preset'     => $preset,
            'entity_ids' => $entities,
            'group_ids'  => $groups,
            'issued_at'  => $now,
            'expires_at' => $now + $ttlSeconds,
            'label'      => substr(preg_replace('/[^a-zA-Z0-9._-]/', '', $label) ?? 'tv', 0, 32),
            'scope'      => 'wallboard:read',
        ];

        $encodedPayload = self::base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
        $sig = hash_hmac('sha256', $encodedPayload, $this->currentSecret, true);

        return $encodedPayload . '.' . self::base64UrlEncode($sig);
    }

    /**
     * Verify a v2 kiosk token using constant-time HMAC comparison against current_secret
     * and (during the grace window) previous_secret.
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

        $now = ($this->clock)();
        $verifiedWith = null;

        $expectedCurrent = hash_hmac('sha256', $encodedPayload, $this->currentSecret, true);
        if (hash_equals($expectedCurrent, $sig)) {
            $verifiedWith = 'current';
        } elseif ($this->previousSecret !== '' && $this->graceUntil > 0 && $now <= $this->graceUntil) {
            $expectedPrev = hash_hmac('sha256', $encodedPayload, $this->previousSecret, true);
            if (hash_equals($expectedPrev, $sig)) {
                $verifiedWith = 'previous';
            }
        }

        if ($verifiedWith === null) {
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

        $jti = (string) ($claims['jti'] ?? '');
        if ($jti === '' || $this->isRevoked($jti)) {
            return null;
        }

        $preset = (string) ($claims['preset'] ?? '');
        if (!LayoutPreset::isValid($preset)) {
            return null;
        }

        if ((int) ($claims['expires_at'] ?? 0) <= $now) {
            return null;
        }

        if (!isset($claims['entity_ids']) || !is_array($claims['entity_ids']) || $claims['entity_ids'] === []) {
            return null;
        }

        $claims['verified_with'] = $verifiedWith;
        // Provide normalized aliases for downstream consumers.
        $claims['entities'] = array_values(array_map('intval', $claims['entity_ids']));
        $claims['groups'] = array_values(array_map('intval', (array) ($claims['group_ids'] ?? [])));

        return $claims;
    }

    /**
     * Check whether $clientIp matches at least one entry in the IP/CIDR allowlist (fail-closed).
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
