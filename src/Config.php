<?php

declare(strict_types=1);
/**
 *  ------------------------------------------------------------------------
 *  samlSSO
 *
 *  samlSSO was inspired by the initial work of Derrick Smith's
 *  PhpSaml. This project's intend is to address some structural issues
 *  caused by the gradual development of GLPI and the broad amount of
 *  wishes expressed by the community.
 *
 *  Copyright (C) 2024 by Chris Gralike
 *  ------------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of samlSSO plugin for GLPI.
 *
 * samlSSO plugin is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * samlSSO is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with samlSSO. If not, see <http://www.gnu.org/licenses/> or
 * https://choosealicense.com/licenses/gpl-3.0/
 *
 * ------------------------------------------------------------------------
 *
 *  @package    samlSSO
 *  @version    1.4.0
 *  @author     Chris Gralike
 *  @copyright  Copyright (c) 2024 by Chris Gralike
 *  @license    GPLv3+
 *  @see        https://github.com/DonutsNL/samlSSO/readme.md
 *  @link       https://github.com/DonutsNL/samlSSO
 *  @since      1.0.0
 * ------------------------------------------------------------------------
 **/

/**
 * Be careful with PSR4 Namespaces when extending common GLPI objects.
 * Only Characters are allowed in namespaces extending glpi Objects.
 * @see https://github.com/pluginsGLPI/example/issues/51
 * @see https://github.com/DonutsNL/phpsaml2/issues/6
 */

namespace GlpiPlugin\Samlsso;

use Session;
use Migration;
use DBConnection;
use GlpiPlugin\Samlsso\Compat\ConfigCompat;
use GlpiPlugin\Samlsso\Config\ConfigItem;
use GlpiPlugin\Samlsso\Config\ConfigEntity;
use GlpiPlugin\Samlsso\Controller\SamlSsoController;
use GlpiPlugin\Samlsso\LoginFlow\User as SamlUser;

// Version-selected compatibility layer (GLPI 11 untyped / GLPI 12 typed core
// properties). Must be required before the class below extends ConfigCompat.
require_once __DIR__ . '/compat.php';

/**
 * This class Handles the installation and listing of configuration front/config.php
 * is is also the baseClass that extends the CommonDBTM GLPI object. All other
 * glpisaml config classes reference this class for CRUD operations on the config
 * database.
 *
 * $dohistory (true) and $rightname ('config') are carried by ConfigCompat,
 * version-typed for GLPI 11 and GLPI 12; redeclaring them here would be a
 * fatal type-invariance error on one of the two cores.
 */
class Config extends ConfigCompat
{
    private static ?bool $isEnforcedCache = null;
    private static ?int $isOnlyOneConfigCache = null;
    private static array $configIdByEmailDomainCache = [];
    private static ?int $hideLoginFieldsCache = null;
    private static ?bool $isProxiedActiveCache = null;

    /**
     * Clear all static request caches (mainly for testing purposes).
     * @return void
     */
    public static function clearCache(): void
    {
        self::$isEnforcedCache = null;
        self::$isOnlyOneConfigCache = null;
        self::$configIdByEmailDomainCache = [];
        self::$hideLoginFieldsCache = null;
        self::$isProxiedActiveCache = null;
    }

    /**
     * Overloads missing canCreate Setup right and returns canUpdate instead
     *
     * @return bool     Returns true if profile assigned Setup->Setup->Update right
     * @see             https://github.com/pluginsGLPI/example/issues/50
     */
    public static function canCreate(): bool
    {
        return (bool) static::canUpdate();
    }

    /**
     * Overloads missing canDelete Setup right and returns canUpdate instead
     *
     * @return bool     Returns true if profile assigned Setup->Setup->Update right
     * @see             https://github.com/pluginsGLPI/example/issues/50
     */
    public static function canDelete(): bool
    {
        return (bool) static::canUpdate();
    }

    /**
     * Overloads missing canPurge Setup right and returns canUpdate instead
     *
     * @return bool     Returns true if profile assigned Setup->Setup->Update right
     * @see             https://github.com/pluginsGLPI/example/issues/50
     */
    public static function canPurge(): bool
    {
        return (bool) static::canUpdate();
    }

    /**
     * returns class friendly TypeName.
     *
     * @param  int      $nb return plural or singular friendly name.
     * @return string   returns translated friendly name.
     */
    public static function getTypeName($nb = 0): string
    {
        return __('samlSSO', PLUGIN_NAME);
    }

    /**
     * Returns class icon to use in menus and tabs
     *
     * @return string   returns Font Awesome icon className.
     * @see             https://fontawesome.com/search
     */
    public static function getIcon(): string
    {
        return 'fa-fw fas fa-sign-in-alt';
    }

    /**
     * Added links for user convenience.
     *
     * @return array    Array containing requested interface links
     * @see             CommonGLPI::getAdditionalMenuLinks()
     **/
    public static function getAdditionalMenuLinks()
    {
        global $CFG_GLPI;
        // Using fancy URLs hides the add button for CommonDropDowns so we add .php as a workaround.
        $links[__('Excluded paths', PLUGIN_NAME)] = '/plugins/' . PLUGIN_NAME . '/' . SamlSsoController::EXCLUDE_ROUTE . '.php';
        // Fancy urls can be used with rules for some weird reason.
        $links[__('JIT import rules', PLUGIN_NAME)] = '/plugins/' . PLUGIN_NAME . '/' . SamlSsoController::RULES_ROUTE;
        return $links;
    }

    /**
     * Provides search options for DBTM.
     * Do not rely on this, @see CommonDBTM::searchOptions instead.
     *
     * @return array    returns array with requested searchOptions
     * @see             https://glpi-developer-documentation.readthedocs.io/en/master/devapi/search.html
     */
    function rawSearchOptions(): array                          //NOSONAR - phpcs:ignore PSR1.Function.CamelCapsMethodName
    {
        $tab[] = [
            'id'                 => '1',                        // By GLPI convention Name field should have ID 1.
            'table'              => $this->getTable(),
            'field'              => ConfigEntity::NAME,
            'name'               => __('Name', PLUGIN_NAME),
            'massiveaction'      => false,
            'datatype'           => 'itemlink'
        ];
        $tab[] = [
            'id'                 => '2',                        // By GLPI convention ID field should have ID 2.
            'table'              => $this->getTable(),
            'field'              => ConfigEntity::ID,
            'name'               => __('ID', PLUGIN_NAME),
            'massiveaction'      => false, // implicit field is id
            'datatype'           => 'itemlink'
        ];
        $tab[] = [
            'id'                 => '3',                        // If this was the glpi entities_id the id should by convention be ID `86`
            'table'              => $this->getTable(),
            'field'              => ConfigEntity::IDP_ENTITY_ID,
            'name'               => __('Idp entity ID', PLUGIN_NAME),
            'massiveaction'      => false,
            'datatype'           => 'text'
        ];
        $tab[] = [
            'id'                 => '4',
            'table'              => $this->getTable(),
            'field'              => ConfigEntity::IS_ACTIVE,
            'name'               => __('Is active', PLUGIN_NAME),
            'massiveaction'      => false,
            'datatype'           => 'bool'
        ];

        // Lets not be as verbose as default GLPI objects when we do not need to.
        // continue tabId index where we left off.
        $index = 5;
        foreach ((new ConfigEntity())->getFields() as $field) {
            $field['list'] = false;
            // skip the following fields
            if (
                $field[ConfigItem::FIELD] != ConfigEntity::ID            &&
                $field[ConfigItem::FIELD] != ConfigEntity::NAME          &&
                $field[ConfigItem::FIELD] != ConfigEntity::IDP_ENTITY_ID &&
                $field[ConfigItem::FIELD] != ConfigEntity::IS_ACTIVE     &&
                $field[ConfigItem::FIELD] != ConfigEntity::IS_DELETED    &&
                $field[ConfigItem::FIELD] != ConfigEntity::SP_KEY        &&
                $field[ConfigItem::FIELD] != ConfigEntity::SCIM_TOKEN_HASH
            ) {
                // Remap DB fields to Search dataTypes
                if (strstr($field[ConfigItem::TYPE], 'varchar')) {
                    $field[ConfigItem::TYPE] = 'string';
                } elseif ($field[ConfigItem::TYPE] == 'tinyint') {
                    $field[ConfigItem::TYPE] = 'bool';
                } elseif ($field[ConfigItem::TYPE] == 'text') {
                    $field[ConfigItem::TYPE] = 'text';
                } elseif ($field[ConfigItem::TYPE] == 'timestamp') {
                    $field[ConfigItem::TYPE] = 'date';
                } elseif (strstr($field[ConfigItem::TYPE], 'int')) {
                    $field[ConfigItem::TYPE] = 'number';
                }
                // Build tab array
                $tab[] = [
                    'id'                 => $index,
                    'table'              => Config::getTable(),
                    'field'              => $field[ConfigItem::FIELD],
                    'name'               => __(str_replace('_', ' ', ucfirst($field[ConfigItem::FIELD])), PLUGIN_NAME),
                    'datatype'           => $field[ConfigItem::TYPE],
                    'list'               => $field['list'],
                ];
                // Only increase index if we processed an item.
                $index++;
            }
        }
        return $tab;
    }


    /**
     * Get all valid configurations and return config buttons only if config is valid
     * and active.
     *
     * @return array    Array containing configured login buttons
     * @see             src/LoginFlow/showLoginScreen()
     * @since           1.0.0
     */
    public static function getLoginButtons(int $length): array
    {

        global $DB;         // Get global DB object to query the configTable.
        $tplvars = [];      // Define the array used to store the buttons (if any)

        // $length is used to strip the length of the button name to fit the button.
        $length = (is_numeric($length)) ? $length : 255;

        // Iterate through the IDP config rows and generate the buttons for twig template.
        foreach ($DB->request(['FROM' => Config::getTable(), 'WHERE' => [ConfigEntity::IS_DELETED => 0]]) as $value) {
            // Only populate buttons that are considered valid by ConfigEntity;
            $configEntity = new ConfigEntity($value[ConfigEntity::ID]);

            if (
                $configEntity->isValid()         &&     // Must be valid
                $configEntity->isActive()        &&     // Must be active
                !$configEntity->getConfigDomain()
            ) {     // Must not have a domain configured
                // Populate the button we found in the array.
                $tplvars['buttons'][] = [
                    'id'       => $value[ConfigEntity::ID],
                    'icon'     => $value[ConfigEntity::CONF_ICON],
                    'icon_url' => !empty($value[ConfigEntity::CONF_ICON_URL]) ? $value[ConfigEntity::CONF_ICON_URL] : null,
                    'name'     => sprintf("%." . $length . "s", $value[ConfigEntity::NAME])
                ];
                if (!empty($value[ConfigEntity::LOGIN_HEADER_TEXT]) && empty($tplvars['header'])) {
                    $tplvars['header'] = $value[ConfigEntity::LOGIN_HEADER_TEXT];
                }
            }
        }

        // Return the buttons (if any) else empty array.
        return $tplvars;
    }

    /**
     * Returns true if any of the configured IdPs is set to enforced.
     * this will hide the password and database fields from the login
     * page.
     *
     * @return bool
     * @see             src/LoginFlow/showLoginScreen()
     * @since           1.0.0
     */
    public static function getIsEnforced(): bool
    {
        if (self::$isEnforcedCache !== null) {
            return self::$isEnforcedCache;
        }
        // Get global DB object to query the configTable.
        global $DB;

        // Return true only if at least one ACTIVE, non-deleted IdP configuration enforces SSO
        self::$isEnforcedCache = (count($DB->request([
            'FROM'  => Config::getTable(),
            'WHERE' => [
                ConfigEntity::ENFORCE_SSO => 1,
                ConfigEntity::IS_ACTIVE   => 1,
                ConfigEntity::IS_DELETED  => 0,
            ],
        ])) > 0);
        return self::$isEnforcedCache;
    }

    /**
     * Returns true if at least one active, non-deleted IdP configuration operates behind a trusted reverse proxy.
     *
     * @return bool
     */
    public static function isProxiedActive(): bool
    {
        if (self::$isProxiedActiveCache !== null) {
            return self::$isProxiedActiveCache;
        }
        global $DB;
        self::$isProxiedActiveCache = (count($DB->request([
            'FROM'  => Config::getTable(),
            'WHERE' => [
                ConfigEntity::PROXIED    => 1,
                ConfigEntity::IS_ACTIVE  => 1,
                ConfigEntity::IS_DELETED => 0,
            ],
        ])) > 0);
        return self::$isProxiedActiveCache;
    }

    /**
     * Returns the configId if there is only 1 configuration present.
     *
     * @return  bool
     * @see             src/LoginFlow/doAuth()
     * @since           1.1.5
     */
    public static function getIsOnlyOneConfig(): int
    {
        if (self::$isOnlyOneConfigCache !== null) {
            return self::$isOnlyOneConfigCache;
        }
        // Get global DB object to query the configTable.
        global $DB;

        // Query table glpi_plugin_samlsso_configs where is_deleted = 0 and is_active = 1.
        $res = $DB->request([
            'FROM' => Config::getTable(),
            'WHERE' => [
                ConfigEntity::IS_DELETED  => 0,
                ConfigEntity::IS_ACTIVE => 1
            ],
        ]);
        // If we only get exactly one row, return the found ID
        if (count($res) == 1) {
            // Assign the result to a var
            $row = $res->current();
            self::$isOnlyOneConfigCache = (is_numeric($row[ConfigEntity::ID])) ? (int)$row[ConfigEntity::ID] : 0;
            // If we find more then one row return 0
            // because we cant enforce multiple idps
        } else {
            self::$isOnlyOneConfigCache = 0;
        }
        return self::$isOnlyOneConfigCache;
    }

    /**
     * Search saml configurations based on provided username@[domain.ext]
     * and return the configuration ID of the matching saml configuration.
     *
     * @return  int     ConfigId
     * @see             https://codeberg.org/QuinQuies/glpisaml/issues/3
     * @since           1.1.3
     */
    public static function getConfigIdByEmailDomain(string $fielda): int
    {
        if (array_key_exists($fielda, self::$configIdByEmailDomainCache)) {
            return self::$configIdByEmailDomainCache[$fielda];
        }
        // Get global DB object to query the configTable.
        global $DB;
        $upn = filter_var($fielda, FILTER_VALIDATE_EMAIL);
        if (!$upn) {
            // Username is not formatted as an email address, return 0
            self::$configIdByEmailDomainCache[$fielda] = 0;
            return 0;
        }
        // This is now guaranteed to work since $upn is a valid email string
        $userDomain = explode('@', $upn)[1];
        // QUERY DATABASE
        // We explicitly exclude both '' and NULL from the search.
        $req = $DB->request([
            'SELECT' => [ConfigEntity::ID, ConfigEntity::CONF_DOMAIN],
            'FROM'   => Config::getTable(),
            'WHERE'  => [
                ConfigEntity::IS_ACTIVE => 1,
                ConfigEntity::IS_DELETED => 0,
                ['NOT' => [ConfigEntity::CONF_DOMAIN => '']],
                ['NOT' => [ConfigEntity::CONF_DOMAIN => null]]
            ]
        ]);
        // VALIDATE DATABASE REQUEST
        // In strict mode, we can't assume $DB->request() always returns an iterable object.
        // If the query fails, it might return false or null.
        if (!$req) {
            self::$configIdByEmailDomainCache[$fielda] = 0;
            return 0;
        }
        // PROCESS ROWS
        // If $req is an empty iterator, this loop is safely skipped.
        foreach ($req as $row) {
            // VALIDATION: Ensure the row data is a valid string before exploding.
            // This prevents errors if the row or field is malformed.
            if (!empty($row[ConfigEntity::CONF_DOMAIN]) && is_string($row[ConfigEntity::CONF_DOMAIN])) {
                // Create domain array from the database result.
                $confDomainsArray = explode(',', $row[ConfigEntity::CONF_DOMAIN]);
                // Trim whitespace from each domain in the array
                $configured_domains_array = array_map('trim', $confDomainsArray);
                // Search the array for our userDomain.
                if (in_array($userDomain, $configured_domains_array)) {
                    // FINAL VALIDATION: Ensure the ID is valid before returning.
                    if (!empty($row[ConfigEntity::ID])) {      //NOSONAR BY DESIGN
                        self::$configIdByEmailDomainCache[$fielda] = (int) $row[ConfigEntity::ID];
                        return (int) $row[ConfigEntity::ID];
                    }
                    // If ID is bad, continue loop just in case of duplicate domain
                } // If no match continue to the next row.
            } // If row data is not a string, this row is skipped, preventing errors.
        } // foreach Loop.
        self::$configIdByEmailDomainCache[$fielda] = 0;
        return 0;
    }


    /**
     * If we have a IDP with a valid email configured, then
     * we also need to hide the login fields.
     * @return  int     ConfigId
     * @see             https://codeberg.org/QuinQuies/glpisaml/issues/3
     * @since           1.1.3
     */
    public static function getHideLoginFields(): int
    {
        if (self::$hideLoginFieldsCache !== null) {
            return self::$hideLoginFieldsCache;
        }
        // Get global DB object to query the configTable.
        global $DB;

        // Verify there is at least 'one' domain.tld configured.
        // Only ACTIVE, non-deleted configurations are taken into account:
        // hiding the password field while no enabled IdP can consume the
        // login would lock every user out of the login form
        // ('Empty login or password'). This aligns with getConfigIdByEmailDomain()
        // and getLoginButtons(), which both require an active configuration.
        $req = $DB->request([
            'SELECT'   =>  ConfigEntity::CONF_DOMAIN,
            'FROM'     =>  Config::getTable(),
            'WHERE' => [
                ConfigEntity::IS_ACTIVE => 1,
                ConfigEntity::IS_DELETED => 0,
                'NOT' => [ConfigEntity::CONF_DOMAIN => ['youruserdomain.tld', '']]
            ]
        ]);

        self::$hideLoginFieldsCache = ($req->numrows() > 0) ? 1 : 0;
        return self::$hideLoginFieldsCache;
    }


    /**
     * Install or upgrade the samlSSO Identity Provider configurations table.
     *
     * @param   Migration   $migration Plugin migration information;
     * @return  void
     * @see                 GLPISaml/hook.php
     */
    public static function install(Migration $migration): void
    {
        // Get global DB object to query the configTable.
        global $DB;

        // Set the layout
        $default_charset    = DBConnection::getDefaultCharset();
        $default_collation  = DBConnection::getDefaultCollation();
        $default_key_sign   = DBConnection::getDefaultPrimaryKeySignOption();

        // Get the class Table: glpi_plugin_samlsso_configs;
        $table              = getTableForItemType(static::class);

        // Create the base table if it does not yet exist;
        // Do not update this table for later versions, use the migration class;
        if (!$DB->tableExists($table)) {
            $migration->displayMessage("Installing $table");
            $query = <<<SQL
            CREATE TABLE `$table` (
            `id`                            INT {$default_key_sign} NOT NULL auto_increment,
            `name`                          VARCHAR(255) NOT NULL,
            `conf_domain`                   VARCHAR(50) NOT NULL,
            `conf_icon`                     VARCHAR(50) NOT NULL,
            `conf_icon_url`                 VARCHAR(255) NULL,
            `login_header_text`             VARCHAR(255) NULL,
            `enforce_sso`                   tinyint NOT NULL DEFAULT '0',
            `proxied`                       tinyint NOT NULL DEFAULT '0',
            `strict`                        tinyint NOT NULL DEFAULT '0',
            `debug`                         tinyint NOT NULL DEFAULT '0',
            `expose_sp_metadata`            tinyint NOT NULL DEFAULT '0',
            `user_jit`                      tinyint NOT NULL DEFAULT '0',
            `sync_on_login`                 tinyint NOT NULL DEFAULT '0',
            `request_timeout`               int NOT NULL DEFAULT '15',
            `inactivity_timeout`            int NOT NULL DEFAULT '0',
            `sp_certificate`                TEXT NOT NULL,
            `sp_private_key`                TEXT NOT NULL,
            `sp_private_key_source`         VARCHAR(25) NOT NULL DEFAULT 'db',
            `sp_nameid_format`              VARCHAR(128) NOT NULL,
            `idp_entity_id`                 VARCHAR(128) NOT NULL,
            `idp_single_sign_on_service`    VARCHAR(128) NOT NULL,
            `idp_single_logout_service`     VARCHAR(128) NOT NULL,
            `idp_certificate`               TEXT NOT NULL,
            `requested_authn_context`       TEXT NOT NULL,
            `requested_authn_context_comparison` VARCHAR(25) NOT NULL,
            `security_nameidencrypted`      tinyint NOT NULL DEFAULT '0',
            `security_authnrequestssigned`  tinyint NOT NULL DEFAULT '0',
            `force_authn`                   tinyint NOT NULL DEFAULT '0',
            `security_logoutrequestsigned`  tinyint NOT NULL DEFAULT '0',
            `security_logoutresponsesigned` tinyint NOT NULL DEFAULT '0',
            `security_wantmessagessigned`   tinyint NOT NULL DEFAULT '0',
            `security_wantassertionssigned` tinyint NOT NULL DEFAULT '0',
            `security_wantassertionsencrypted` tinyint NOT NULL DEFAULT '0',
            `security_signmetadata`         tinyint NOT NULL DEFAULT '0',
            `security_wantnameid`           tinyint NOT NULL DEFAULT '0',
            `compress_requests`             tinyint NOT NULL DEFAULT '0',
            `compress_responses`            tinyint NOT NULL DEFAULT '0',
            `validate_xml`                  tinyint NOT NULL DEFAULT '0',
            `validate_destination`          tinyint NOT NULL DEFAULT '0',
            `lowercase_url_encoding`        tinyint NOT NULL DEFAULT '0',
            `comment`                       text NULL,
            `saml_xml_structure`            text NULL,
            `scim_enabled`                  tinyint NOT NULL DEFAULT '0',
            `scim_token_hash`               VARCHAR(128) NOT NULL DEFAULT '',
            `scim_token_source`             VARCHAR(16) NOT NULL DEFAULT 'db',
            `scim_allowed_ips`              TEXT NULL,
            `scim_deprovision`              VARCHAR(16) NOT NULL DEFAULT 'disable',
            `scim_group_policy`             VARCHAR(24) NOT NULL DEFAULT 'create_scoped',
            `is_active`                     tinyint NOT NULL DEFAULT '0',
            `is_deleted`                    tinyint NOT NULL default '0',
            `date_creation`                 timestamp NULL DEFAULT CURRENT_TIMESTAMP,
            `date_mod`                      timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$default_charset} COLLATE={$default_collation} ROW_FORMAT=COMPRESSED;
            SQL;
            $DB->doQuery($query);
            Session::addMessageAfterRedirect("🆗 Installed: $table.");
        }

        if ($DB->tableExists($table)) {
            $migration->displayMessage("Updating table layout for $table");
            $query = <<<SQL
                ALTER TABLE $table
                MODIFY COLUMN `conf_domain` varchar(255) null;
            SQL;
            $DB->doQuery($query);

            if (!$DB->fieldExists($table, ConfigEntity::SAML_XML_STRUCTURE, false)) {
                $migration->addField($table, ConfigEntity::SAML_XML_STRUCTURE, 'text', ['value' => null]);
            }

            if (!$DB->fieldExists($table, ConfigEntity::REQUEST_TIMEOUT, false)) {
                $migration->addField($table, ConfigEntity::REQUEST_TIMEOUT, 'integer', ['value' => 15]);
            }

            if (!$DB->fieldExists($table, ConfigEntity::INACTIVITY_TIMEOUT, false)) {
                $migration->addField($table, ConfigEntity::INACTIVITY_TIMEOUT, 'integer', ['value' => 0]);
            }

            if (!$DB->fieldExists($table, ConfigEntity::SYNC_ON_LOGIN, false)) {
                $migration->addField($table, ConfigEntity::SYNC_ON_LOGIN, 'bool', ['value' => '0']);
            }

            if (!$DB->fieldExists($table, ConfigEntity::SECURITY_WANTMESSAGESSIGNED, false)) {
                $migration->addField($table, ConfigEntity::SECURITY_WANTMESSAGESSIGNED, 'bool', ['value' => '0']);
            }

            if (!$DB->fieldExists($table, ConfigEntity::SECURITY_WANTASSERTIONSSIGNED, false)) {
                $migration->addField($table, ConfigEntity::SECURITY_WANTASSERTIONSSIGNED, 'bool', ['value' => '0']);
            }

            if (!$DB->fieldExists($table, ConfigEntity::SECURITY_WANTASSERTIONSENCRYPTED, false)) {
                $migration->addField($table, ConfigEntity::SECURITY_WANTASSERTIONSENCRYPTED, 'bool', ['value' => '0']);
            }

            if (!$DB->fieldExists($table, ConfigEntity::SECURITY_SIGNMETADATA, false)) {
                $migration->addField($table, ConfigEntity::SECURITY_SIGNMETADATA, 'bool', ['value' => '0']);
            }

            if (!$DB->fieldExists($table, ConfigEntity::SECURITY_WANTNAMEID, false)) {
                $migration->addField($table, ConfigEntity::SECURITY_WANTNAMEID, 'bool', ['value' => '0']);
            }

            if (!$DB->fieldExists($table, ConfigEntity::SP_KEY_SOURCE, false)) {
                $migration->addField($table, ConfigEntity::SP_KEY_SOURCE, 'string', ['value' => 'db']);
            }

            if (!$DB->fieldExists($table, ConfigEntity::FORCE_AUTHN, false)) {
                $migration->addField($table, ConfigEntity::FORCE_AUTHN, 'bool', ['value' => '0']);
            }

            if (!$DB->fieldExists($table, ConfigEntity::CONF_ICON_URL, false)) {
                $migration->addField($table, ConfigEntity::CONF_ICON_URL, 'string', ['value' => null]);
            }

            if (!$DB->fieldExists($table, ConfigEntity::LOGIN_HEADER_TEXT, false)) {
                $migration->addField($table, ConfigEntity::LOGIN_HEADER_TEXT, 'string', ['value' => null]);
            }

            if (!$DB->fieldExists($table, ConfigEntity::SCIM_ENABLED, false)) {
                $migration->addField($table, ConfigEntity::SCIM_ENABLED, 'bool', ['value' => '0']);
            }

            if (!$DB->fieldExists($table, ConfigEntity::SCIM_TOKEN_HASH, false)) {
                $migration->addField($table, ConfigEntity::SCIM_TOKEN_HASH, 'string', ['value' => '']);
            }

            if (!$DB->fieldExists($table, ConfigEntity::SCIM_TOKEN_SOURCE, false)) {
                $migration->addField($table, ConfigEntity::SCIM_TOKEN_SOURCE, 'string', ['value' => 'db']);
            }

            if (!$DB->fieldExists($table, ConfigEntity::SCIM_ALLOWED_IPS, false)) {
                $migration->addField($table, ConfigEntity::SCIM_ALLOWED_IPS, 'text', ['value' => null]);
            }

            if (!$DB->fieldExists($table, ConfigEntity::SCIM_DEPROVISION, false)) {
                $migration->addField($table, ConfigEntity::SCIM_DEPROVISION, 'string', ['value' => 'disable']);
            }

            if (!$DB->fieldExists($table, ConfigEntity::SCIM_GROUP_POLICY, false)) {
                $migration->addField($table, ConfigEntity::SCIM_GROUP_POLICY, 'string', ['value' => 'create_scoped']);
            }

            $addedExposeSpMetadata = false;
            if (!$DB->fieldExists($table, ConfigEntity::EXPOSE_SP_METADATA, false)) {
                $migration->addField($table, ConfigEntity::EXPOSE_SP_METADATA, 'bool', ['value' => '0']);
                $addedExposeSpMetadata = true;
            }

            $migration->migrationOneTable($table);

            if ($addedExposeSpMetadata) {
                $existingMetaRows = $DB->request([
                    'SELECT' => [ConfigEntity::ID, ConfigEntity::DEBUG],
                    'FROM'   => $table,
                ]);
                foreach ($existingMetaRows as $metaRow) {
                    $DB->update(
                        $table,
                        [ConfigEntity::EXPOSE_SP_METADATA => empty($metaRow[ConfigEntity::DEBUG]) ? 0 : 1],
                        [ConfigEntity::ID => (int) $metaRow[ConfigEntity::ID]]
                    );
                }
            }

            /**
             * Normalize columns previously created with bare 'tinyint' or ignored 'default' keys
             * on <= 1.3.2-rc upgrades (#173): backfill NULL values first so MySQL strict mode accepts NOT NULL.
             */
            $boolColsToNormalize = [
                ConfigEntity::SYNC_ON_LOGIN,
                ConfigEntity::SECURITY_WANTMESSAGESSIGNED,
                ConfigEntity::SECURITY_WANTASSERTIONSSIGNED,
                ConfigEntity::SECURITY_WANTASSERTIONSENCRYPTED,
                ConfigEntity::SECURITY_SIGNMETADATA,
                ConfigEntity::SECURITY_WANTNAMEID,
                ConfigEntity::FORCE_AUTHN,
            ];
            foreach ($boolColsToNormalize as $boolCol) {
                if ($DB->fieldExists($table, $boolCol, false)) {
                    $DB->update($table, [$boolCol => 0], [$boolCol => null]);
                    $migration->changeField($table, $boolCol, $boolCol, 'bool', ['value' => '0']);
                }
            }

            $intColsToNormalize = [
                ConfigEntity::REQUEST_TIMEOUT    => 15,
                ConfigEntity::INACTIVITY_TIMEOUT => 0,
            ];
            foreach ($intColsToNormalize as $intCol => $defaultVal) {
                if ($DB->fieldExists($table, $intCol, false)) {
                    $DB->update($table, [$intCol => $defaultVal], [$intCol => null]);
                    $migration->changeField($table, $intCol, $intCol, 'integer', ['value' => $defaultVal]);
                }
            }

            $migration->migrationOneTable($table);

            /**
             * Migrate existing plaintext SP private keys stored in the database to GLPIKey encryption,
             * and upgrade legacy unnamespaced SAML/SCIM glpi_users.auths_id bindings (1..999) to
             * User::AUTHS_ID_OFFSET + $cfgId (1,000,000 + $cfgId) so they never collide with glpi_authldaps.
             */
            $legacyConfigIds = [];
            $existingRows = $DB->request([
                'SELECT' => [ConfigEntity::ID, ConfigEntity::SP_KEY, ConfigEntity::SP_KEY_SOURCE],
                'FROM'   => $table,
            ]);
            foreach ($existingRows as $row) {
                $cfgId = (int)($row[ConfigEntity::ID] ?? 0);
                if ($cfgId > 0 && $cfgId < \GlpiPlugin\Samlsso\LoginFlow\User::AUTHS_ID_OFFSET) {
                    $legacyConfigIds[] = $cfgId;
                }
                $keySource = (string)($row[ConfigEntity::SP_KEY_SOURCE] ?? 'db');
                $rawKey    = (string)($row[ConfigEntity::SP_KEY] ?? '');
                if ($keySource === 'db' && $rawKey !== '' && str_starts_with(trim($rawKey), '-----BEGIN')) {
                    $encryptedKey = ConfigEntity::encryptPrivateKey($rawKey);
                    if ($encryptedKey !== $rawKey && method_exists($DB, 'update')) {
                        $DB->update(
                            $table,
                            [ConfigEntity::SP_KEY => $encryptedKey],
                            [ConfigEntity::ID => $cfgId]
                        );
                    }
                }
            }

            if (!empty($legacyConfigIds) && $DB->tableExists('glpi_users') && method_exists($DB, 'update')) {
                $externalAuthType = class_exists('\Auth') && defined('\Auth::EXTERNAL') ? (int)\Auth::EXTERNAL : 4;
                $legacyUsers = $DB->request([
                    'SELECT' => [SamlUser::USERID, SamlUser::AUTHS_ID, SamlUser::USER_DN],
                    'FROM'   => 'glpi_users',
                    'WHERE'  => [
                        SamlUser::AUTHTYPE => $externalAuthType,
                        SamlUser::AUTHS_ID => array_values(array_unique($legacyConfigIds)),
                    ],
                ]);
                foreach ($legacyUsers as $legacyUser) {
                    $uid = (int)($legacyUser[SamlUser::USERID] ?? 0);
                    $oldAuthsId = (int)($legacyUser[SamlUser::AUTHS_ID] ?? 0);
                    $userDn = trim((string)($legacyUser[SamlUser::USER_DN] ?? ''));
                    if ($uid > 0 && $oldAuthsId > 0 && $oldAuthsId < SamlUser::AUTHS_ID_OFFSET && $userDn === '') {
                        $DB->update(
                            'glpi_users',
                            [SamlUser::AUTHS_ID => SamlUser::toAuthsId($oldAuthsId)],
                            [SamlUser::USERID => $uid]
                        );
                    }
                }
            }

            Session::addMessageAfterRedirect("🆗 Updated: $table layout.");
        }
    }

    /**
     * Return list of fields that must not be disclosed in history logs or search.
     *
     * @return array
     */
    public static function getUndisclosedFields(): array
    {
        return [ConfigEntity::SP_KEY, ConfigEntity::SCIM_TOKEN_HASH];
    }

    /**
     * Prepare input for adding a new configuration entry.
     * Encrypts the SP private key using GLPIKey if provided.
     *
     * @param array $input
     * @return array|false
     */
    public function prepareInputForAdd($input)
    {
        $input = parent::prepareInputForAdd($input);
        if ($input === false) {
            return false;
        }
        if (!empty($input[ConfigEntity::SP_KEY])) {
            $input[ConfigEntity::SP_KEY] = ConfigEntity::encryptPrivateKey($input[ConfigEntity::SP_KEY]);
        }
        return $input;
    }

    /**
     * Prepare input for updating an existing configuration entry.
     * Encrypts the SP private key using GLPIKey if provided.
     *
     * @param array $input
     * @return array|false
     */
    public function prepareInputForUpdate($input)
    {
        $input = parent::prepareInputForUpdate($input);
        if ($input === false) {
            return false;
        }
        if (!empty($input[ConfigEntity::SP_KEY])) {
            $input[ConfigEntity::SP_KEY] = ConfigEntity::encryptPrivateKey($input[ConfigEntity::SP_KEY]);
        }
        return $input;
    }

    /**
     * Back up and drop the samlSSO Identity Provider configurations table on plugin uninstall.
     *
     * @param   Migration $migration    - Plugin migration information;
     * @return  void
     * @see                             - GLPISaml/hook.php
     */
    public static function uninstall(Migration $migration): void
    {
        global $DB;
        $table = getTableForItemType(static::class);
        // Clear sensitive private keys before backing up table on uninstall
        if ($DB->tableExists($table) && $DB->fieldExists($table, ConfigEntity::SP_KEY, false)) {
            $clearSecrets = [ConfigEntity::SP_KEY => ''];
            if ($DB->fieldExists($table, ConfigEntity::SCIM_TOKEN_HASH, false)) {
                $clearSecrets[ConfigEntity::SCIM_TOKEN_HASH] = '';
            }
            $DB->update($table, $clearSecrets, [ConfigEntity::ID => ['>', 0]]);
        }
        // Make this smarter in the future. Never create a backup
        // when the source table is empty and an existing table is
        // populated! Allow user to restore from backup table. Current
        // implementation will 'overwrite' the backup with an empty
        // table if uninstall->reinstall->uninstall is performed.
        $migration->backupTables([$table]);
        Session::addMessageAfterRedirect("🆗 backup: $table.");
        $migration->dropTable($table);
        Session::addMessageAfterRedirect("🆗 Removed: $table.");
    }
}
