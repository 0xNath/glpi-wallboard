<?php

declare(strict_types=1);

/**
 * Authorization for glpi-wallboard:
 * - Interactive GLPI session with profile right plugin_wallboard_view + active entities
 * - Scoped read-only KioskTokenManager (v2: dual-key rotation, preset claim, JTI revocation)
 * - Scoped read-only KioskToken (v1: backward compatibility)
 *
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Wallboard;

final class Access
{
    public const RIGHTNAME = 'plugin_wallboard_view';

    private Config $config;
    private ?KioskToken $kioskToken;
    private ?KioskTokenManager $kioskTokenManager;

    /** @var callable(): bool|null */
    private $sessionRightChecker;

    /** @var callable(): int[]|null */
    private $sessionEntitiesProvider;

    /**
     * @param Config                  $config
     * @param KioskToken|null         $kioskToken
     * @param callable(): bool|null   $sessionRightChecker
     * @param callable(): int[]|null  $sessionEntitiesProvider
     * @param KioskTokenManager|null  $kioskTokenManager
     */
    public function __construct(
        Config $config,
        ?KioskToken $kioskToken = null,
        ?callable $sessionRightChecker = null,
        ?callable $sessionEntitiesProvider = null,
        ?KioskTokenManager $kioskTokenManager = null
    ) {
        $this->config = $config;
        $this->kioskToken = $kioskToken;
        $this->sessionRightChecker = $sessionRightChecker;
        $this->sessionEntitiesProvider = $sessionEntitiesProvider;
        $this->kioskTokenManager = $kioskTokenManager;
    }

    public static function install(): void
    {
        if (class_exists(\ProfileRight::class)) {
            \ProfileRight::addProfileRights([self::RIGHTNAME]);
        }
    }

    public static function uninstall(): void
    {
        if (class_exists(\ProfileRight::class)) {
            \ProfileRight::deleteProfileRights([self::RIGHTNAME]);
        }
    }

    /**
     * Authorize a wallboard request via either a kiosk token (v2 or v1) or an authenticated GLPI session.
     *
     * Returns an authorization context:
     * ['mode' => 'kiosk'|'session', 'entities' => int[], 'groups' => int[], 'label' => string, 'preset' => string|null]
     *
     * @param string|null $token    Optional kiosk token
     * @param string      $clientIp Remote IP address
     * @return array{mode: string, entities: int[], groups: int[], label: string, preset: string|null}
     */
    public function authorize(?string $token, string $clientIp): array
    {
        if ($token !== null && $token !== '') {
            if (!$this->config->isKioskEnabled()) {
                throw new \RuntimeException('Kiosk mode is disabled.', 403);
            }

            $claims = null;

            // Try v2 KioskTokenManager first (dual-key rotation + preset claim + JTI revocation).
            try {
                $manager = $this->kioskTokenManager ?? KioskTokenManager::fromConfig($this->config);
                $claims = $manager->verify($token, $clientIp);
            } catch (\Throwable) {
                $claims = null;
            }

            // Fall back to v1 KioskToken for backward compatibility.
            if ($claims === null) {
                $verifier = $this->kioskToken ?? KioskToken::fromConfig($this->config);
                $claims = $verifier->verify($token, $clientIp);
            }

            if ($claims === null) {
                throw new \RuntimeException('Invalid, expired, revoked, or IP-restricted kiosk token.', 403);
            }

            $preset = isset($claims['preset']) && is_string($claims['preset']) && LayoutPreset::isValid($claims['preset'])
                ? $claims['preset']
                : null;

            return [
                'mode'     => 'kiosk',
                'entities' => array_values(array_map('intval', (array) $claims['entities'])),
                'groups'   => array_values(array_map('intval', (array) ($claims['groups'] ?? []))),
                'label'    => (string) ($claims['label'] ?? 'kiosk'),
                'preset'   => $preset,
            ];
        }

        if (!$this->hasSessionViewRight()) {
            throw new \RuntimeException('Missing plugin_wallboard_view right.', 403);
        }

        $entities = $this->getSessionEntities();
        if ($entities === []) {
            throw new \RuntimeException('No active entities available for current session.', 403);
        }

        return [
            'mode'     => 'session',
            'entities' => $entities,
            'groups'   => [],
            'label'    => 'session',
            'preset'   => null,
        ];
    }

    /**
     * Intersect requested entity IDs with authorized entity IDs (fail-closed).
     *
     * @param int[] $authorizedEntities
     * @param int[] $requestedEntities
     * @return int[]
     */
    public static function filterEntities(array $authorizedEntities, array $requestedEntities): array
    {
        if ($requestedEntities === []) {
            return $authorizedEntities;
        }
        $filtered = array_values(array_intersect(
            array_map('intval', $authorizedEntities),
            array_map('intval', $requestedEntities)
        ));
        if ($filtered === []) {
            throw new \RuntimeException('Requested entity is outside authorized scope.', 403);
        }
        return $filtered;
    }

    /**
     * Strict CSP header string for front/wallboard.php.
     */
    public static function cspHeader(): string
    {
        return "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self' ws: wss:; object-src 'none'; frame-ancestors 'self'";
    }

    private function hasSessionViewRight(): bool
    {
        if ($this->sessionRightChecker !== null) {
            return (bool) ($this->sessionRightChecker)();
        }
        if (!class_exists(\Session::class)) {
            return false;
        }
        $readConst = defined('READ') ? READ : 1;
        return \Session::haveRight(self::RIGHTNAME, $readConst);
    }

    /**
     * @return int[]
     */
    private function getSessionEntities(): array
    {
        if ($this->sessionEntitiesProvider !== null) {
            return array_values(array_unique(array_map('intval', ($this->sessionEntitiesProvider)())));
        }
        if (isset($_SESSION['glpiactiveentities']) && is_array($_SESSION['glpiactiveentities'])) {
            return array_values(array_unique(array_map('intval', $_SESSION['glpiactiveentities'])));
        }
        return [];
    }
}
