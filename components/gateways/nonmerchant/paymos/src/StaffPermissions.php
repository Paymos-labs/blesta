<?php

declare(strict_types=1);

namespace PaymosBlesta;

/**
 * Blesta staff permissions of the companion plugin (paymos.admin_connect / paymos.admin_refunds).
 *
 * Releases before them let every staff member open Connect and Refunds. Blesta adds the
 * permissions on upgrade but grants them to nobody, so the plugin grants them to every staff
 * group of the company once (nobody loses access; admins narrow it in Staff > Groups) and only
 * then lets the controllers enforce them. A fresh install is granted by Blesta itself.
 */
final class StaffPermissions
{
    public const PLUGIN_DIR = 'paymos';
    public const ALIASES = array('paymos.admin_connect', 'paymos.admin_refunds');
    public const STATUS_ACTIVE = 'active';
    public const STATUS_UNREGISTERED = 'unregistered';
    public const STATUS_ERROR = 'error';
    private const GRANTED_SETTING = 'staff_permissions_granted_company_';

    /** @var array<int, array{0: string, 1: string}> */
    private const QUALIFYING_PRIVILEGES = array(
        array('admin_company_gateways', '*'),
        array('admin_company_gateways', 'manage'),
        array('admin_billing', '*'),
        array('admin_clients', '*'),
    );

    public static function isGranted(CredentialStore $settings): bool
    {
        return $settings->getSetting(self::GRANTED_SETTING . self::companyId()) === '1';
    }

    public static function markGranted(CredentialStore $settings): void
    {
        $settings->putSetting(self::GRANTED_SETTING . self::companyId(), '1');
    }

    /**
     * Synchronize plugin staff permissions on upgrade: grants Paymos permissions ONLY to staff
     * groups that already hold qualifying billing/gateway privileges (never read-only/support groups).
     *
     * Returns:
     * - STATUS_ACTIVE: permissions are granted/active and MUST be enforced via staffMayUse()
     * - STATUS_UNREGISTERED: clean Blesta read confirmed permissions are not registered yet (pre-upgrade)
     * - STATUS_ERROR: models/plugin/grant failed; callers MUST fail closed
     */
    public static function syncUpgradePermissions(CredentialStore $settings, ?int $pluginId = null): string
    {
        if (self::isGranted($settings)) {
            return self::STATUS_ACTIVE;
        }
        if (!class_exists('Loader') || !method_exists('Loader', 'loadModels')) {
            return self::STATUS_ERROR;
        }

        $host = new \stdClass();
        \Loader::loadModels($host, array('PluginManager', 'Permissions', 'StaffGroups'));
        if (!isset($host->Permissions, $host->StaffGroups)
            || !method_exists($host->Permissions, 'getByAlias')
            || !method_exists($host->Permissions, 'authorized')
            || !method_exists($host->StaffGroups, 'getAll')
            || !method_exists($host->StaffGroups, 'grantPermission')) {
            return self::STATUS_ERROR;
        }

        if ($pluginId === null || $pluginId <= 0) {
            $pluginId = self::installedPluginId($host);
        }
        if ($pluginId === null || $pluginId <= 0) {
            return self::STATUS_ERROR;
        }

        // grantPermission() grants only permissions Blesta has already stored for the plugin.
        foreach (self::ALIASES as $alias) {
            if (!$host->Permissions->getByAlias($alias, $pluginId, '*')) {
                return self::STATUS_UNREGISTERED;
            }
        }

        $companyId = self::companyId();
        $groups = $host->StaffGroups->getAll($companyId);
        if (!is_array($groups) || count($groups) === 0) {
            return self::STATUS_ERROR;
        }
        foreach ($groups as $group) {
            if (is_object($group) && isset($group->id)
                && self::groupHasBillingOrGatewayPrivilege($host->Permissions, (int) $group->id, $companyId)) {
                $host->StaffGroups->grantPermission((int) $group->id, $pluginId);
            }
        }
        if (method_exists($host->StaffGroups, 'errors') && !empty($host->StaffGroups->errors())) {
            return self::STATUS_ERROR;
        }

        self::markGranted($settings);
        return self::STATUS_ACTIVE;
    }

    /**
     * Grant the plugin permissions to eligible billing/gateway staff groups of the company, once.
     * Returns true when they are granted (now or earlier); false otherwise.
     */
    public static function grantToAllStaffGroups(CredentialStore $settings, ?int $pluginId = null): bool
    {
        return self::syncUpgradePermissions($settings, $pluginId) === self::STATUS_ACTIVE;
    }

    /**
     * Whether a staff member's group holds $alias (Blesta Permissions::authorized()).
     */
    public static function staffMayUse(int $staffId, string $alias): bool
    {
        if ($staffId <= 0 || !class_exists('Loader') || !method_exists('Loader', 'loadModels')) {
            return false;
        }

        $host = new \stdClass();
        \Loader::loadModels($host, array('StaffGroups', 'Permissions'));
        if (!isset($host->StaffGroups, $host->Permissions)
            || !method_exists($host->StaffGroups, 'getStaffGroupByStaff')
            || !method_exists($host->Permissions, 'authorized')) {
            return false;
        }

        $group = $host->StaffGroups->getStaffGroupByStaff($staffId, self::companyId());
        if (!is_object($group) || !isset($group->id)) {
            return false;
        }

        return (bool) $host->Permissions->authorized('staff_group_' . (int) $group->id, $alias, '*', 'staff', self::companyId());
    }

    /**
     * Whether a staff member's group already holds qualifying billing/gateway privileges.
     */
    public static function staffHasBillingOrGatewayPrivilege(int $staffId): bool
    {
        if ($staffId <= 0 || !class_exists('Loader') || !method_exists('Loader', 'loadModels')) {
            return false;
        }

        $host = new \stdClass();
        \Loader::loadModels($host, array('StaffGroups', 'Permissions'));
        if (!isset($host->StaffGroups, $host->Permissions)
            || !method_exists($host->StaffGroups, 'getStaffGroupByStaff')
            || !method_exists($host->Permissions, 'authorized')) {
            return false;
        }

        $companyId = self::companyId();
        $group = $host->StaffGroups->getStaffGroupByStaff($staffId, $companyId);
        if (!is_object($group) || !isset($group->id)) {
            return false;
        }

        return self::groupHasBillingOrGatewayPrivilege($host->Permissions, (int) $group->id, $companyId);
    }

    public static function companyId(): int
    {
        if (class_exists('Configure') && method_exists('Configure', 'get')) {
            $raw = \Configure::get('Blesta.company_id');
            if ($raw !== null && $raw !== '' && is_scalar($raw)) {
                return (int) $raw;
            }
        }

        return 1;
    }

    public static function isPrimaryCompany(): bool
    {
        return self::companyId() === 1;
    }

    public static function assertPrimaryCompany(): void
    {
        if (!self::isPrimaryCompany()) {
            throw new \RuntimeException('paymos_company_unsupported', 403);
        }
    }

    /**
     * Verify a Blesta invoice object belongs to company 1 whenever company metadata is available.
     *
     * @param object $invoice
     */
    public static function invoiceBelongsToPrimaryCompany(object $invoice): bool
    {
        if (isset($invoice->company_id) && $invoice->company_id !== '' && (int) $invoice->company_id !== 1) {
            return false;
        }
        if (isset($invoice->client_company_id) && $invoice->client_company_id !== '' && (int) $invoice->client_company_id !== 1) {
            return false;
        }

        if (isset($invoice->client_id) && is_numeric($invoice->client_id) && (int) $invoice->client_id > 0
            && class_exists('Loader') && method_exists('Loader', 'loadModels')) {
            try {
                $host = new \stdClass();
                \Loader::loadModels($host, array('Clients'));
                if (isset($host->Clients) && is_object($host->Clients) && method_exists($host->Clients, 'get')) {
                    $client = $host->Clients->get((int) $invoice->client_id);
                    if (is_object($client) && isset($client->company_id) && $client->company_id !== '' && (int) $client->company_id !== 1) {
                        return false;
                    }
                }
            } catch (\Throwable $e) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param object $permissions
     */
    private static function groupHasBillingOrGatewayPrivilege(object $permissions, int $groupId, int $companyId): bool
    {
        if ($groupId <= 0 || !method_exists($permissions, 'authorized')) {
            return false;
        }
        $aro = 'staff_group_' . $groupId;
        foreach (self::QUALIFYING_PRIVILEGES as $privilege) {
            if ((bool) $permissions->authorized($aro, $privilege[0], $privilege[1], 'staff', $companyId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param object $host
     */
    private static function installedPluginId($host): ?int
    {
        if (!isset($host->PluginManager) || !method_exists($host->PluginManager, 'getByDir')) {
            return null;
        }
        $plugins = $host->PluginManager->getByDir(self::PLUGIN_DIR, self::companyId());
        return is_array($plugins) && isset($plugins[0]->id) ? (int) $plugins[0]->id : null;
    }
}
