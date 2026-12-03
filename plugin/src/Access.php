<?php

declare(strict_types=1);

/**
 * Authorization for glpi-wallboard:
 * - Interactive GLPI session with profile right plugin_wallboard_view + active entities
 * - Scoped read-only KioskToken (HMAC + expiration + IP allowlist + entity scope)
 *
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Wallboard;

final class Access
{
    public const RIGHTNAME = 'plugin_wallboard_view';

    private Config $config;
    private ?KioskToken $kioskToken;

    /** @var callable(): bool|null */
    private $sessionRightChecker;

    /** @var callable(): int[]|null */
    private $sessionEntitiesProvider;

    /**
     * @param Config                  $config
     * @param KioskToken|null         $kioskToken
     * @param callable(): bool|null   $sessionRightChecker
     * @param callable(): int[]|null  $sessionEntitiesProvider
     */
    public function __construct(
        Config $config,
        ?KioskToken $kioskToken = null,
        ?callable $sessionRightChecker = null,
        ?callable $sessionEntitiesProvider = null
    ) {
        $this->config = $config;
        $this->kioskToken = $kioskToken;
        $this->sessionRightChecker = $sessionRightChecker;
        $this->sessionEntitiesProvider = $sessionEntitiesProvider;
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
     * Authorize a wallboard request via either a kiosk token or an authenticated GLPI session.
     *
     * Returns an authorization context:
     * ['mode' => 'kiosk'|'session', 'entities' => int[], 'groups' => int[], 'label' => string]
     *
     * @param string|null $token    Optional kiosk token
     * @param string      $clientIp Remote IP address
     * @return array{mode: string, entities: int[], groups: int[], label: string}
     */
    public function authorize(?string $token, string $clientIp): array
    {
        if ($token !== null && $token !== '') {
            if (!$this->config->isKioskEnabled()) {
                throw new \RuntimeException('Kiosk mode is disabled.', 403);
            }

            $verifier = $this->kioskToken ?? KioskToken::fromConfig($this->config);
            $claims = $verifier->verify($token, $clientIp);
            if ($claims === null) {
                throw new \RuntimeException('Invalid, expired, or IP-restricted kiosk token.', 403);
            }

            return [
                'mode'     => 'kiosk',
                'entities' => array_values(array_map('intval', (array) $claims['entities'])),
                'groups'   => array_values(array_map('intval', (array) ($claims['groups'] ?? []))),
                'label'    => (string) ($claims['label'] ?? 'kiosk'),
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
