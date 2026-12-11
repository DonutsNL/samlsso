<?php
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
 *  @version    1.4.1
 *  @author     Chris Gralike
 *  @copyright  Copyright (c) 2024 by Chris Gralike
 *  @license    GPLv3+
 *  @see        https://github.com/DonutsNL/samlSSO/readme.md
 *  @link       https://github.com/DonutsNL/samlSSO
 *  @since      1.0.0
 * ------------------------------------------------------------------------
 **/

declare(strict_types=1);

/**
 * UserProvisioningTest.php
 * 
 * Unit tests validating GLPI user lookup, JIT (Just-In-Time) provisioning,
 * rule engine processing, and groups/profiles updates.
 */

namespace GlpiPlugin\Samlsso\Tests {

    require_once __DIR__ . '/Shims.php';
    require_once __DIR__ . '/../src/LoginFlow.php';
    require_once __DIR__ . '/../src/LoginFlow/User.php';
    require_once __DIR__ . '/TestHarness.php';

    use GlpiPlugin\Samlsso\LoginFlow\User as SamlUser;
    use GlpiPlugin\Samlsso\Config\ConfigEntity;
    use GlpiPlugin\Samlsso\Config\MockConfigEntity;
    use GlpiPlugin\Samlsso\RuleSamlCollection;

    /**
     * UserProvisioningTest class.
     * Evaluates user provisioning logic, rights modifications, and rule processing mappings.
     */
    class UserProvisioningTest extends TestHarness {

        /**
         * UserProvisioningTest constructor.
         * Sets up the global user mock handlers.
         */
        public function __construct() {
            parent::__construct();
            \User::$mockObject = new TestableGlpiUser();
        }

        /**
         * Constructs a standard set of mock user attributes.
         *
         * @param string $name User login name.
         * @param string $email User email address.
         * @return array Mock user attribute dataset.
         */
        private function getFullUserData(string $name, string $email): array {
            return [
                SamlUser::NAME          => $name,
                SamlUser::EMAIL         => [$email],
                SamlUser::SAMLGROUPS    => ['Admins'],
                SamlUser::SAMLJOBTITLE  => 'Manager',
                SamlUser::SAMLCOUNTRY   => 'NL',
                SamlUser::SAMLCITY      => 'Amsterdam',
                SamlUser::SAMLSTREET    => 'Main St'
            ];
        }

        /**
         * Test retrieving an existing user from the database by login name.
         *
         * @throws \Exception if user is not found or matches an incorrect ID.
         */
        public function testExistingUserByName(): void {
            $userData = $this->getFullUserData('john.doe', 'john.doe@example.com');
            \User::$mockObject->mockUserData = [
                'id'         => 123,
                'name'       => 'john.doe',
                'email'      => 'john.doe@example.com',
                'authtype'   => 4,
                'auths_id'   => SamlUser::toAuthsId(5),
                'is_deleted' => 0,
                'is_active'  => 1
            ];
            MockConfigEntity::$mockFields[ConfigEntity::ID] = 5;
            $configEntity = new ConfigEntity(5);
            $samlUser = new SamlUser();
            $glpiUser = $samlUser->getOrCreateUser($userData, $configEntity);
            if (!isset($glpiUser->fields['id']) || $glpiUser->fields['id'] !== 123) {
                throw new \Exception("Existing user lookup failed.");
            }
            echo "✅ Existing user lookup by NameId\n";
        }

        /**
         * Test JIT user creation when the user does not exist yet.
         *
         * @throws \Exception if user is not successfully created or doesn't match mock ID.
         */
        public function testJitUserCreation(): void {
            $userData = $this->getFullUserData('new.user', 'new.user@example.com');
            \User::$mockObject->mockUserData = null;
            MockConfigEntity::$mockFields[ConfigEntity::USER_JIT] = 1;
            MockConfigEntity::$mockFields[ConfigEntity::ID] = 5;
            \User::$mockObject->mockIdToReturn = 999;
            \User::$mockObject->createdUserData = ['id' => 999, 'name' => 'new.user', 'email' => 'new.user@example.com'];
            $configEntity = new ConfigEntity(5);
            $samlUser = new SamlUser();
            $glpiUser = $samlUser->getOrCreateUser($userData, $configEntity);
            if (!isset($glpiUser->fields['id']) || $glpiUser->fields['id'] !== 999) {
                throw new \Exception("JIT User creation failed.");
            }
            $lastAddedInput = \User::$mockObject->addedUserData ?? [];
            if ((int)($lastAddedInput['auths_id'] ?? 0) !== SamlUser::toAuthsId(5)) {
                throw new \Exception("Expected JIT User::add() auths_id=" . SamlUser::toAuthsId(5) . ", got " . ($lastAddedInput['auths_id'] ?? 'null'));
            }
            echo "✅ JIT User creation and Rule engine invocation\n";
        }

        /**
         * Test that JIT user creation is strictly disabled if the IDP configuration JIT setting is false (0).
         *
         * @throws \Exception if the JIT process does not trigger a PrintFatalLoginError exception.
         */
        public function testJitDisabledRespectsIdpConfig(): void {
            \GlpiPlugin\Samlsso\LoginFlow::$throwOnError = true;
            try {
                $userData = $this->getFullUserData('new.user', 'new.user@example.com');
                \User::$mockObject->mockUserData = null;
                
                // Setup ConfigEntity with JIT disabled and valid ID
                MockConfigEntity::$mockFields[ConfigEntity::USER_JIT] = 0;
                MockConfigEntity::$mockFields[ConfigEntity::NAME] = 'Disabled JIT IDP';
                MockConfigEntity::$mockFields[ConfigEntity::ID] = 5;

                $configEntity = new ConfigEntity(5);
                $samlUser = new SamlUser();

                try {
                    $samlUser->getOrCreateUser($userData, $configEntity);
                    throw new \Exception("Expected PrintFatalLoginError due to disabled JIT, but method completed.");
                } catch (\Exception $e) {
                    if (str_contains($e->getMessage(), 'is disabled for: Disabled JIT IDP')) {
                        echo "✅ JIT disabled respects IDP config\n";
                    } else {
                        throw $e;
                    }
                }
            } finally {
                \GlpiPlugin\Samlsso\LoginFlow::$throwOnError = false;
            }
        }

        /**
         * Test that each action registered in RuleSaml has a corresponding handler in User::updateUserRights.
         *
         * @throws \Exception if a registered action key is missing a handler mapping.
         */
        public function testRuleActionsHaveHandlers(): void {
            $rule = new \GlpiPlugin\Samlsso\RuleSaml();
            $actions = $rule->getActions();

            $actionKeys = array_keys($actions);

            $reflector = new \ReflectionClass(SamlUser::class);
            $fileName = $reflector->getFileName();
            $classSource = file_get_contents($fileName);

            $mapping = [
                'entities_id'          => 'User::ENTITY_ID',
                'profiles_id'          => 'User::PROFILESID',
                'is_recursive'         => 'User::PROFILE_RECURSIVE',
                'is_active'            => 'is_active',
                '_entities_id_default' => 'User::ENTITY_DEFAULT',
                'specific_groups_id'   => 'User::GROUP_DEFAULT',
                'groups_id'            => 'User::GROUPID',
                '_profiles_id_default' => 'User::PROFILE_DEFAULT',
                'timezone'             => 'timezone',
                'locations_id'         => 'locations_id',
                'usercategories_id'    => 'usercategories_id',
                'usertitles_id'        => 'usertitles_id',
                'language'             => 'language'
            ];

            foreach ($actionKeys as $key) {
                $searchString = $mapping[$key] ?? $key;
                if (!str_contains($classSource, $searchString)) {
                    throw new \Exception("Rule action key '{$key}' does not have a corresponding handler in User class.");
                }
            }

            echo "✅ All registered SAML JIT Rule actions have corresponding code handlers\n";
        }

        /**
         * Test updating group and profile rights for a user context.
         */
        public function testUpdateUserRights(): void {
            $samlUser = new SamlUser();

            // Clear tracking arrays
            \Group_User::$added = [];
            \User::$mockObject->updatedUserData = null;

            // Simulate actual rule engine output keys:
            // - specific_groups_id (GROUP_DEFAULT) => assigns user to a group
            // - groups_id (GROUPID) => sets user default group
            $params = [
                SamlUser::RULEOUTPUT => [
                    SamlUser::USERSID => 999,
                    SamlUser::GROUP_DEFAULT => 50,
                    SamlUser::GROUPID => 60,
                    SamlUser::PROFILESID => 5
                ]
            ];

            $samlUser->updateUserRights($params);

            // 1. Verify user was added to the group
            if (empty(\Group_User::$added) || \Group_User::$added[0]['groups_id'] !== 50) {
                throw new \Exception("Group assignment handler failed to add user to group 50 via Group_User.");
            }

            // 2. Verify default group was updated on the user object
            $updatedData = \User::$mockObject->updatedUserData;
            if ($updatedData === null || ($updatedData['groups_id'] ?? null) !== 60) {
                throw new \Exception("User defaults handler failed to update default groups_id to 60.");
            }

            echo "✅ User rights update (Groups/Profiles)\n";
        }

        /**
         * Test that synchronization of claims and rules engine rerun works on login
         * for existing users when sync_on_login is active.
         */
        public function testSyncOnLogin(): void {
            $samlUser = new SamlUser();
            MockConfigEntity::$mockFields[ConfigEntity::ID] = 5;
            $configEntity = new ConfigEntity(5);
            
            // Setup mock existing user fields
            \User::$mockObject->mockUserData = [
                'id'         => 999,
                'name'       => 'existing_user',
                'email'      => 'existing@example.com',
                'authtype'   => 4,
                'auths_id'   => SamlUser::toAuthsId(5),
                'is_deleted' => 0,
                'is_active'  => 1
            ];
            
            // 1. Sync on Login is disabled: should not trigger update
            MockConfigEntity::$mockFields[ConfigEntity::SYNC_ON_LOGIN] = 0;
            \User::$mockObject->mockUpdateCalled = false;
            
            $userFields = $this->getFullUserData('existing_user', 'existing@example.com');
            $resUser = $samlUser->getOrCreateUser($userFields, $configEntity);
            
            if (\User::$mockObject->mockUpdateCalled) {
                throw new \Exception("User update was triggered on login even though sync_on_login is disabled.");
            }
            
            // 2. Sync on Login is enabled: should trigger update
            MockConfigEntity::$mockFields[ConfigEntity::SYNC_ON_LOGIN] = 1;
            \User::$mockObject->mockUpdateCalled = false;
            
            $resUser = $samlUser->getOrCreateUser($userFields, $configEntity);
            
            if (!\User::$mockObject->mockUpdateCalled) {
                throw new \Exception("User update was NOT triggered on login even though sync_on_login is enabled.");
            }
            
            echo "✅ Synchronize claim mappings and rerun rules engine on login verified\n";
        }

        /**
         * Test that claim resync detailed trace logging records field changes correctly.
         *
         * @throws \Exception if the trace log doesn't match the simulated changes.
         */
        public function testSyncOnLoginTraceLogging(): void {
            $samlUser = new SamlUser();
            MockConfigEntity::$mockFields[ConfigEntity::ID] = 5;
            $configEntity = new ConfigEntity(5);
            
            \User::$mockObject->mockUserData = [
                'id'         => 999,
                'name'       => 'existing_user',
                'realname'   => 'OldRealName',
                'firstname'  => 'OldFirstName',
                'mobile'     => '12345',
                'phone'      => '67890',
                'email'      => 'existing@example.com',
                'authtype'   => 4,
                'auths_id'   => SamlUser::toAuthsId(5),
                'is_deleted' => 0,
                'is_active'  => 1
            ];
            
            MockConfigEntity::$mockFields[ConfigEntity::SYNC_ON_LOGIN] = 1;
            
            $userFields = $this->getFullUserData('existing_user', 'newemail@example.com');
            $userFields[SamlUser::REALNAME] = 'NewRealName';
            $userFields[SamlUser::FIRSTNAME] = 'NewFirstName';
            
            /* Emulate LoginState */
            $state = new class extends \GlpiPlugin\Samlsso\LoginState {
                public array $traces = [];
                public function __construct() {}
                public function addLoginFlowTrace(array $condition): bool {
                    $this->traces = array_merge($this->traces, $condition);
                    return true;
                }
            };
            
            $resUser = $samlUser->getOrCreateUser($userFields, $configEntity, $state);
            
            if (!isset($state->traces['syncUpdatedFields'])) {
                throw new \Exception("Sync changes trace log was not written.");
            }
            
            $logContent = $state->traces['syncUpdatedFields'];
            if (!str_contains($logContent, "realname: 'OldRealName' => 'NewRealName'") ||
                !str_contains($logContent, "firstname: 'OldFirstName' => 'NewFirstName'") ||
                !str_contains($logContent, "email added: 'newemail@example.com'")) {
                throw new \Exception("Sync changes trace log has incorrect detail: " . $logContent);
            }

            if (!isset($state->traces['rulesEngineInput']) || !isset($state->traces['rulesEngineOutput'])) {
                throw new \Exception("Rules engine inputs or outputs were not logged.");
            }
            
            echo "✅ Synchronize claim mappings trace logging verified\n";
        }

        /**
         * Test that synchronization checks user emails case-insensitively.
         */
        public function testSyncOnLoginCaseInsensitiveEmail(): void {
            $samlUser = new SamlUser();
            MockConfigEntity::$mockFields[ConfigEntity::ID] = 5;
            $configEntity = new ConfigEntity(5);
            
            \User::$mockObject->mockUserData = [
                'id'         => 999,
                'name'       => 'existing_user',
                'email'      => 'existing@example.com',
                'authtype'   => 4,
                'auths_id'   => SamlUser::toAuthsId(5),
                'is_deleted' => 0,
                'is_active'  => 1
            ];
            
            MockConfigEntity::$mockFields[ConfigEntity::SYNC_ON_LOGIN] = 1;
            
            // Set response from DB to mock user's email in glpi_useremails
            $this->db->setResponse('glpi_useremails', [
                ['email' => 'Existing@Example.Com']
            ]);
            
            // New incoming SAML email has different casing: existing@example.com
            $userFields = $this->getFullUserData('existing_user', 'existing@example.com');
            
            /* Emulate LoginState */
            $state = new class extends \GlpiPlugin\Samlsso\LoginState {
                public array $traces = [];
                public function __construct() {}
                public function addLoginFlowTrace(array $condition): bool {
                    $this->traces = array_merge($this->traces, $condition);
                    return true;
                }
            };
            
            $resUser = $samlUser->getOrCreateUser($userFields, $configEntity, $state);
            
            if (isset($state->traces['syncUpdatedFields']) && str_contains($state->traces['syncUpdatedFields'], "email added")) {
                throw new \Exception("Email casing mismatch incorrectly triggered a duplicate email addition.");
            }
            
            echo "✅ Case-insensitive user email comparison on sync_on_login verified\n";
        }

        /**
         * Test that synchronization on login does not overwrite existing GLPI user
         * attributes when SAML claims are absent (evaluating to false/null) (Issue #146).
         */
        public function testSyncOnLoginDoesNotOverwriteWithEmptyClaims(): void {
            $samlUser = new SamlUser();
            MockConfigEntity::$mockFields[ConfigEntity::ID] = 5;
            $configEntity = new ConfigEntity(5);

            \User::$mockObject->mockUserData = [
                'id'         => 999,
                'name'       => 'existing_user',
                'email'      => 'existing@example.com',
                'mobile'     => '+31612345678',
                'phone'      => '+31201234567',
                'authtype'   => 4,
                'auths_id'   => SamlUser::toAuthsId(5),
                'is_deleted' => 0,
                'is_active'  => 1
            ];

            MockConfigEntity::$mockFields[ConfigEntity::SYNC_ON_LOGIN] = 1;

            $this->db->setResponse('glpi_useremails', [
                ['email' => 'existing@example.com']
            ]);

            // Incoming SAML assertion has realname, but mobile and phone claims are absent (false/null)
            $userFields = [
                SamlUser::NAME          => 'existing_user',
                SamlUser::REALNAME      => 'NewRealName',
                SamlUser::FIRSTNAME     => 'NewFirstName',
                SamlUser::MOBILE        => false,
                SamlUser::PHONE         => null,
                SamlUser::EMAIL         => ['existing@example.com'],
            ];

            \User::$mockObject->mockUpdateCalled = false;
            \User::$mockObject->updatedUserData = null;

            $samlUser->getOrCreateUser($userFields, $configEntity);

            if (!\User::$mockObject->mockUpdateCalled) {
                throw new \Exception("User update was not called when valid fields changed.");
            }

            $updatePayload = \User::$mockObject->updatedUserData ?? [];
            if (array_key_exists(SamlUser::MOBILE, $updatePayload)) {
                throw new \Exception("Empty/false SAML claim 'mobile' was included in update payload, overwriting existing user data.");
            }
            if (array_key_exists(SamlUser::PHONE, $updatePayload)) {
                throw new \Exception("Empty/null SAML claim 'phone' was included in update payload, overwriting existing user data.");
            }
            if (!isset($updatePayload[SamlUser::REALNAME]) || $updatePayload[SamlUser::REALNAME] !== 'NewRealName') {
                throw new \Exception("Valid SAML claim 'realname' was not updated.");
            }

            echo "✅ sync_on_login does not overwrite attributes with empty/false claims (Issue #146)\n";
        }

        /**
         * Test that multiple JIT rules assigning different profiles are additive
         * and do not delete previously assigned profiles (Issue #153).
         */
        public function testAdditiveProfileAssignments(): void {
            $samlUser = new SamlUser();
            \Profile_User::$added = [];
            \Profile_User::$deleted = [];

            /* Rule 1 assigns profile 5 */
            $params1 = [
                SamlUser::RULEOUTPUT => [
                    SamlUser::USERSID    => 101,
                    SamlUser::PROFILESID => 5,
                    SamlUser::ENTITY_ID  => 1
                ]
            ];
            $samlUser->updateUserRights($params1);

            /* Rule 2 assigns profile 8 */
            $params2 = [
                SamlUser::RULEOUTPUT => [
                    SamlUser::USERSID    => 101,
                    SamlUser::PROFILESID => 8,
                    SamlUser::ENTITY_ID  => 1
                ]
            ];
            $samlUser->updateUserRights($params2);

            if (count(\Profile_User::$added) < 2) {
                throw new \Exception("Expected at least 2 profile assignments, found " . count(\Profile_User::$added));
            }

            /* Verify that profile 5 was NOT deleted by Rule 2 */
            foreach (\Profile_User::$deleted as $del) {
                if (isset($del['profiles_id']) && (int)$del['profiles_id'] === 5) {
                    throw new \Exception("Profile 5 was incorrectly deleted when assigning profile 8 (non-additive).");
                }
            }

            echo "✅ JIT multi-profile assignments are additive across rules (Issue #153)\n";
        }

        /**
         * Test JIT rule assigning profile and entity via _profiles_id_default and
         * _entities_id_default, defaulting recursive to 0, and cleaning up initial
         * Root entity profile authorization (Issue #156).
         */
        public function testProfileAndEntityAssignmentDefaultsAndRootCleanup(): void {
            $samlUser = new SamlUser();
            \Profile_User::$added = [];
            \Profile_User::$deleted = [];

            /* Emulate existing initial user profile in Root entity (0) */
            \Profile_User::$userProfiles[202] = [
                1 => ['id' => 1, 'profiles_id' => 9, 'entities_id' => 0]
            ];

            $params = [
                SamlUser::RULEOUTPUT => [
                    SamlUser::USERSID         => 202,
                    SamlUser::PROFILE_DEFAULT => 9,
                    SamlUser::ENTITY_DEFAULT  => 27
                ]
            ];

            $samlUser->updateUserRights($params);

            /* 1. Verify profile 9 assigned to entity 27 with is_recursive = 0 */
            $foundTarget = false;
            foreach (\Profile_User::$added as $entry) {
                if (
                    (int)($entry[SamlUser::PROFILESID] ?? 0) === 9 &&
                    (int)($entry[SamlUser::ENTITY_ID] ?? 0) === 27 &&
                    (int)($entry[SamlUser::PROFILE_RECURSIVE] ?? 1) === 0
                ) {
                    $foundTarget = true;
                    break;
                }
            }
            if (!$foundTarget) {
                throw new \Exception("Profile 9 with entity 27 and is_recursive=0 was not added via Profile_User.");
            }

            /* 2. Verify root profile authorization (id => 1) was deleted */
            $deletedRoot = false;
            foreach (\Profile_User::$deleted as $del) {
                if (isset($del['id']) && (int)$del['id'] === 1) {
                    $deletedRoot = true;
                    break;
                }
            }
            if (!$deletedRoot) {
                throw new \Exception("Initial Root entity profile authorization was not cleaned up when assigning non-root entity.");
            }

            echo "✅ Profile/Entity assignment with defaults and Root cleanup verified (Issue #156)\n";
        }

        /**
         * Test that identical user defaults do not trigger failure or unnecessary update
         * when database fields already match current settings (Issue #148).
         */
        public function testIdempotentUserDefaultsNoLogWarning(): void {
            $samlUser = new SamlUser();

            \User::$mockObject->mockUserData = [
                'id'          => 303,
                'name'        => 'existing_jit_user',
                'entities_id' => 0,
                'profiles_id' => 3,
                'is_active'   => 1
            ];

            \User::$mockObject->mockUpdateCalled = false;

            $params = [
                SamlUser::RULEOUTPUT => [
                    SamlUser::USERSID         => 303,
                    SamlUser::PROFILE_DEFAULT => 3,
                    SamlUser::ENTITY_DEFAULT  => 0,
                    'is_active'               => 1
                ]
            ];

            $samlUser->updateUserRights($params);

            /* Since fields already matched in DB, mock update should not be invoked needlessly */
            if (\User::$mockObject->mockUpdateCalled) {
                throw new \Exception("User update was unnecessarily called when DB fields already match current settings.");
            }

            echo "✅ Idempotent user defaults update does not fail or warn needlessly (Issue #148)\n";
        }

        /**
         * Test that attempting to link or log in to a local GLPI account (authtype = Auth::DB_GLPI)
         * or the local super-admin 'glpi' is blocked with a fatal login error.
         */
        public function testLocalAccountLinkingBlocked(): void {
            \GlpiPlugin\Samlsso\LoginFlow::$throwOnError = true;
            try {
                $userData = $this->getFullUserData('local_admin', 'local_admin@example.com');
                \User::$mockObject->mockUserData = [
                    'id'        => 501,
                    'name'      => 'local_admin',
                    'email'     => 'local_admin@example.com',
                    'authtype'  => 1,
                    'is_deleted' => 0,
                    'is_active' => 1
                ];

                $configEntity = new ConfigEntity(5);
                $samlUser = new SamlUser();

                try {
                    $samlUser->getOrCreateUser($userData, $configEntity);
                    throw new \Exception("Expected fatal login error when linking local GLPI account, but login succeeded.");
                } catch (\Exception $e) {
                    if (!str_contains($e->getMessage(), 'uses local GLPI authentication and cannot be linked')) {
                        throw $e;
                    }
                }

                // Also test 'glpi' username block even if authtype is not explicitly 1
                $glpiData = $this->getFullUserData('glpi', 'glpi@example.com');
                \User::$mockObject->mockUserData = [
                    'id'        => 1,
                    'name'      => 'glpi',
                    'email'     => 'glpi@example.com',
                    'authtype'  => 0,
                    'is_deleted' => 0,
                    'is_active' => 1
                ];
                try {
                    $samlUser->getOrCreateUser($glpiData, $configEntity);
                    throw new \Exception("Expected fatal login error when linking glpi super-admin account, but login succeeded.");
                } catch (\Exception $e) {
                    if (!str_contains($e->getMessage(), 'uses local GLPI authentication and cannot be linked')) {
                        throw $e;
                    }
                }

                // Also test cross-IdP account binding rejection (auths_id mismatch)
                $otherIdpData = $this->getFullUserData('idp2_user', 'idp2_user@example.com');
                \User::$mockObject->mockUserData = [
                    'id'        => 505,
                    'name'      => 'idp2_user',
                    'email'     => 'idp2_user@example.com',
                    'authtype'  => 4,
                    'auths_id'  => SamlUser::toAuthsId(9),
                    'is_deleted' => 0,
                    'is_active' => 1
                ];
                MockConfigEntity::$mockFields[ConfigEntity::ID] = 5;
                try {
                    $samlUser->getOrCreateUser($otherIdpData, $configEntity);
                    throw new \Exception("Expected fatal login error when account is bound to another IdP (auths_id=9 vs idpId=5).");
                } catch (\Exception $e) {
                    if (!str_contains($e->getMessage(), 'bound to a different authentication source')) {
                        throw $e;
                    }
                }

                echo "✅ Local GLPI and cross-IdP account linking blocked\n";
            } finally {
                \GlpiPlugin\Samlsso\LoginFlow::$throwOnError = false;
            }
        }

        /**
         * Test that syncUserFieldsOnLogin strips protected fields (authtype, password, comment, user_dn, etc.)
         * and never passes them to User::update().
         */
        public function testSyncUserFieldsProtectsSensitiveFields(): void {
            $samlUser = new SamlUser();

            \User::$mockObject->mockUserData = [
                'id'        => 502,
                'name'      => 'sso_user',
                'email'     => 'sso_user@example.com',
                'authtype'  => 4,
                'is_deleted' => 0,
                'is_active' => 1
            ];

            \User::$mockObject->mockUpdateCalled = false;
            \User::$mockObject->updatedUserData = null;

            // Enable SYNC_ON_LOGIN
            MockConfigEntity::$mockFields[ConfigEntity::SYNC_ON_LOGIN] = 1;
            MockConfigEntity::$mockFields[ConfigEntity::ID] = 5;

            $configEntity = new ConfigEntity(5);

            $maliciousClaims = [
                SamlUser::NAME       => 'sso_user',
                SamlUser::REALNAME   => 'Updated Realname',
                SamlUser::FIRSTNAME  => 'Updated Firstname',
                SamlUser::AUTHTYPE   => 1,
                SamlUser::PASSWORD   => 'hacked_password',
                SamlUser::PASSWORDN  => 'hacked_password',
                SamlUser::COMMENT    => 'malicious comment overwrite',
                'user_dn'            => 'cn=malicious,dc=example,dc=com',
                'auths_id'           => 99,
                'api_token'          => 'malicious_token',
                'personal_token'     => 'malicious_personal_token'
            ];

            $glpiUser = new \User();
            $glpiUser->fields = \User::$mockObject->mockUserData;

            $method = new \ReflectionMethod(SamlUser::class, 'syncUserFieldsOnLogin');
            $method->setAccessible(true);
            $method->invoke($samlUser, $glpiUser, $maliciousClaims, null);

            if (!\User::$mockObject->mockUpdateCalled) {
                throw new \Exception("Expected User::update to be called during syncUserFieldsOnLogin.");
            }

            $updated = \User::$mockObject->updatedUserData;
            $forbiddenKeys = ['authtype', 'password', 'password2', 'comment', 'user_dn', 'auths_id', 'api_token', 'personal_token'];
            foreach ($forbiddenKeys as $forbidden) {
                if (isset($updated[$forbidden])) {
                    throw new \Exception("Forbidden field '$forbidden' was present in User::update() payload!");
                }
            }

            if (($updated[SamlUser::REALNAME] ?? '') !== 'Updated Realname') {
                throw new \Exception("Legitimate field 'realname' was not updated properly.");
            }

            echo "✅ Protected fields stripped during syncUserFieldsOnLogin\n";
        }

        /**
         * Test Issue #197: registration_number changes are tracked and synthetic rule keys are stripped
         * from User::update() (and do not trigger redundant DB writes when only synthetic keys exist).
         */
        public function testSyncUserFieldsRegistrationNumberAndSyntheticStripping(): void {
            $samlUser = new SamlUser();
            MockConfigEntity::$mockFields[ConfigEntity::SYNC_ON_LOGIN] = 1;
            MockConfigEntity::$mockFields[ConfigEntity::ID] = 5;

            $this->db->setResponse('glpi_useremails', [
                ['email' => 'emp@example.com']
            ]);

            $glpiUser = new \User();
            $glpiUser->fields = [
                'id'                  => 600,
                'name'                => 'emp_user',
                'registration_number' => 'EMP-001',
                'authtype'            => 4,
                'auths_id'            => 5,
                'is_deleted'          => 0,
                'is_active'           => 1,
            ];

            // 1. Only synthetic rule keys + existing email -> must NOT invoke User::update()
            \User::$mockObject->mockUpdateCalled = false;
            \User::$mockObject->updatedUserData = null;

            $onlySyntheticClaims = [
                SamlUser::EMAIL        => ['emp@example.com'],
                SamlUser::SAMLGROUPS   => ['Admins', 'Users'],
                SamlUser::SAMLJOBTITLE => 'Engineer',
                SamlUser::SAMLCOUNTRY  => 'NL',
                SamlUser::SAMLCITY     => 'Utrecht',
                SamlUser::SAMLSTREET   => 'Oudegracht 10',
                '_saml_rule_fields'    => ['department' => 'IT'],
            ];

            $method = new \ReflectionMethod(SamlUser::class, 'syncUserFieldsOnLogin');
            $method->setAccessible(true);
            $method->invoke($samlUser, $glpiUser, $onlySyntheticClaims, null);

            if (\User::$mockObject->mockUpdateCalled) {
                throw new \Exception("User::update() should NOT be called when only synthetic rule keys and unchanged email are present!");
            }

            // 2. registration_number changed + synthetic rule keys -> updates registration_number, strips synthetic keys, logs trace
            $state = new class extends \GlpiPlugin\Samlsso\LoginState {
                public array $traces = [];
                public function __construct() {}
                public function addLoginFlowTrace(array $condition): bool {
                    $this->traces = array_merge($this->traces, $condition);
                    return true;
                }
            };

            $regUpdateClaims = array_merge($onlySyntheticClaims, [
                SamlUser::REGISTRATION_NUMBER => 'EMP-999',
            ]);

            $method->invoke($samlUser, $glpiUser, $regUpdateClaims, $state);

            if (!\User::$mockObject->mockUpdateCalled) {
                throw new \Exception("Expected User::update() to be called when registration_number changed.");
            }
            $updated = \User::$mockObject->updatedUserData ?? [];
            if (($updated[SamlUser::REGISTRATION_NUMBER] ?? '') !== 'EMP-999') {
                throw new \Exception("Expected registration_number 'EMP-999' in update payload.");
            }
            foreach (['_saml_rule_fields', SamlUser::SAMLGROUPS, SamlUser::SAMLJOBTITLE, SamlUser::SAMLCOUNTRY, SamlUser::SAMLCITY, SamlUser::SAMLSTREET] as $syntheticKey) {
                if (array_key_exists($syntheticKey, $updated)) {
                    throw new \Exception("Synthetic rule key '$syntheticKey' leaked into User::update() payload!");
                }
            }
            if (!str_contains($state->traces['syncUpdatedFields'] ?? '', "registration_number: 'EMP-001' => 'EMP-999'")) {
                throw new \Exception("registration_number diff missing from syncUpdatedFields trace: " . ($state->traces['syncUpdatedFields'] ?? ''));
            }

            echo "✅ registration_number diff tracking and synthetic rule-key stripping verified (Issue #197)\n";
        }

        /**
         * Test Issue #189: scoped candidate resolution via $DB->request() resolves the exact
         * (Auth::EXTERNAL, $idpId) user without triggering CommonDBTM::TooManyResultsException
         * when multiple external rows share a name/email, while still failing closed on any
         * local DB_GLPI / 'glpi' collision or foreign-only (e.g. Auth::LDAP) match.
         */
        public function testScopedMultiIdpCandidateResolutionAndLocalCollisionBlock(): void {
            \GlpiPlugin\Samlsso\LoginFlow::$throwOnError = true;
            try {
                $samlUser = new SamlUser();
                MockConfigEntity::$mockFields[ConfigEntity::ID] = 5;
                MockConfigEntity::$mockFields[ConfigEntity::SYNC_ON_LOGIN] = 0;
                $configEntity = new ConfigEntity(5);

                /**
                 * Case 0: Invalid $idpId <= 0 MUST fail closed immediately.
                 */
                MockConfigEntity::$mockFields[ConfigEntity::ID] = 0;
                $zeroConfigEntity = new ConfigEntity(0);
                try {
                    $samlUser->getOrCreateUser($this->getFullUserData('jdoe', 'jdoe@example.com'), $zeroConfigEntity);
                    throw new \Exception("Expected invalid idpId <= 0 to fail closed, but login succeeded.");
                } catch (\Exception $e) {
                    if (!str_contains($e->getMessage(), 'configuration is invalid or disabled')) {
                        throw $e;
                    }
                }
                MockConfigEntity::$mockFields[ConfigEntity::ID] = 5;

                /**
                 * Case 1: Two SAML IdPs (1000001 and 1000005) both have 'jdoe'.
                 * Must resolve id=702 cleanly without calling getFromDBbyName() (which throws TooManyResultsException).
                 */
                $this->db->setResponse('glpi_users', [
                    ['id' => 701, 'name' => 'jdoe', 'authtype' => 4, 'auths_id' => SamlUser::toAuthsId(1), 'is_deleted' => 0, 'is_active' => 1],
                    ['id' => 702, 'name' => 'jdoe', 'authtype' => 4, 'auths_id' => SamlUser::toAuthsId(5), 'is_deleted' => 0, 'is_active' => 1],
                ]);
                $resolved = $samlUser->getOrCreateUser($this->getFullUserData('jdoe', 'jdoe@example.com'), $configEntity);
                if ((int)($resolved->fields['id'] ?? 0) !== 702) {
                    throw new \Exception("Expected scoped IdP #5 user id=702, got " . ($resolved->fields['id'] ?? 'null'));
                }

                /**
                 * Case 2: Email-based linking across duplicate emails resolves IdP #5 user id=704
                 * when sync_on_login=1, even when glpi_useremails has > 1 row (where User::getFromDBbyEmail returns false).
                 */
                MockConfigEntity::$mockFields[ConfigEntity::SYNC_ON_LOGIN] = 1;
                $this->db->setResponse('glpi_users', [
                    ['id' => 703, 'name' => 'alice.idp1', 'authtype' => 4, 'auths_id' => SamlUser::toAuthsId(1), 'is_deleted' => 0, 'is_active' => 1],
                    ['id' => 704, 'name' => 'alice.idp5', 'authtype' => 4, 'auths_id' => SamlUser::toAuthsId(5), 'is_deleted' => 0, 'is_active' => 1],
                ]);
                $this->db->setResponse('glpi_useremails', [
                    ['users_id' => 703, 'email' => 'alice@example.com'],
                    ['users_id' => 704, 'email' => 'alice@example.com'],
                ]);
                $resolvedByEmail = $samlUser->getOrCreateUser($this->getFullUserData('alice.upn@example.com', 'alice@example.com'), $configEntity);
                if ((int)($resolvedByEmail->fields['id'] ?? 0) !== 704) {
                    throw new \Exception("Expected scoped email-linked user id=704, got " . ($resolvedByEmail->fields['id'] ?? 'null'));
                }

                /**
                 * Case 3: Local DB_GLPI (authtype=1) coexisting with external row MUST still fail closed immediately.
                 */
                $this->db->setResponse('glpi_users', [
                    ['id' => 705, 'name' => 'shared_admin', 'authtype' => 1, 'auths_id' => 0, 'is_deleted' => 0, 'is_active' => 1],
                    ['id' => 706, 'name' => 'shared_admin', 'authtype' => 4, 'auths_id' => SamlUser::toAuthsId(5), 'is_deleted' => 0, 'is_active' => 1],
                ]);
                try {
                    $samlUser->getOrCreateUser($this->getFullUserData('shared_admin', 'shared_admin@example.com'), $configEntity);
                    throw new \Exception("Expected local DB_GLPI collision to fail closed, but login succeeded.");
                } catch (\Exception $e) {
                    if (!str_contains($e->getMessage(), 'uses local GLPI authentication')) {
                        throw $e;
                    }
                }

                /**
                 * Case 4: Foreign-only Auth::LDAP (authtype=3) and authtype=0 (NOT_YET_AUTHENTIFIED) fail closed.
                 */
                $this->db->setResponse('glpi_users', [
                    ['id' => 707, 'name' => 'ldap_only', 'authtype' => 3, 'auths_id' => 2, 'is_deleted' => 0, 'is_active' => 1],
                ]);
                $this->db->setResponse('glpi_useremails', [
                    ['users_id' => 707, 'email' => 'ldap_only@example.com'],
                ]);
                try {
                    $samlUser->getOrCreateUser($this->getFullUserData('ldap_only', 'ldap_only@example.com'), $configEntity);
                    throw new \Exception("Expected foreign Auth::LDAP match to fail closed, but login succeeded.");
                } catch (\Exception $e) {
                    if (!str_contains($e->getMessage(), 'bound to a different authentication source')) {
                        throw $e;
                    }
                }

                $this->db->setResponse('glpi_users', [
                    ['id' => 708, 'name' => 'unauth_row', 'authtype' => 0, 'auths_id' => 0, 'is_deleted' => 0, 'is_active' => 1],
                ]);
                $this->db->clearResponse('glpi_useremails');
                try {
                    $samlUser->getOrCreateUser($this->getFullUserData('unauth_row', 'unauth_row@example.com'), $configEntity);
                    throw new \Exception("Expected authtype=0 match to fail closed, but login succeeded.");
                } catch (\Exception $e) {
                    if (!str_contains($e->getMessage(), 'bound to a different authentication source')) {
                        throw $e;
                    }
                }

                /**
                 * Case 5: One-time adoption of unbound (Auth::EXTERNAL, 0) and legacy (Auth::EXTERNAL, 5, empty user_dn)
                 * rows immediately stamps glpi_users.auths_id = 1000005; non-empty user_dn is rejected.
                 */
                $this->db->updatedRows = [];
                $this->db->setResponse('glpi_users', [
                    ['id' => 709, 'name' => 'unbound_ext', 'authtype' => 4, 'auths_id' => 0, 'user_dn' => '', 'is_deleted' => 0, 'is_active' => 1],
                ]);
                $adoptedUnbound = $samlUser->getOrCreateUser($this->getFullUserData('unbound_ext', 'unbound@example.com'), $configEntity);
                if ((int)($adoptedUnbound->fields['id'] ?? 0) !== 709 || (int)($adoptedUnbound->fields['auths_id'] ?? 0) !== SamlUser::toAuthsId(5)) {
                    throw new \Exception("Expected one-time adoption of unbound external row id=709 with auths_id=1000005.");
                }
                if (empty($this->db->updatedRows) || (int)($this->db->updatedRows[0]['data']['auths_id'] ?? 0) !== SamlUser::toAuthsId(5)) {
                    throw new \Exception("Expected immediate DB update stamping auths_id=1000005 on unbound row.");
                }

                $this->db->updatedRows = [];
                $this->db->setResponse('glpi_users', [
                    ['id' => 710, 'name' => 'legacy_saml', 'authtype' => 4, 'auths_id' => 5, 'user_dn' => null, 'is_deleted' => 0, 'is_active' => 1],
                ]);
                $adoptedLegacy = $samlUser->getOrCreateUser($this->getFullUserData('legacy_saml', 'legacy@example.com'), $configEntity);
                if ((int)($adoptedLegacy->fields['id'] ?? 0) !== 710 || (int)($adoptedLegacy->fields['auths_id'] ?? 0) !== SamlUser::toAuthsId(5)) {
                    throw new \Exception("Expected one-time adoption of legacy row id=710 with auths_id=1000005.");
                }
                if (empty($this->db->updatedRows) || (int)($this->db->updatedRows[0]['data']['auths_id'] ?? 0) !== SamlUser::toAuthsId(5)) {
                    throw new \Exception("Expected immediate DB update stamping auths_id=1000005 on legacy row.");
                }

                $this->db->setResponse('glpi_users', [
                    ['id' => 711, 'name' => 'ext_with_dn', 'authtype' => 4, 'auths_id' => 5, 'user_dn' => 'CN=ExternalCAS,DC=corp,DC=local', 'is_deleted' => 0, 'is_active' => 1],
                ]);
                try {
                    $samlUser->getOrCreateUser($this->getFullUserData('ext_with_dn', 'ext_dn@example.com'), $configEntity);
                    throw new \Exception("Expected (Auth::EXTERNAL, 5) row with non-empty user_dn to fail closed.");
                } catch (\Exception $e) {
                    if (!str_contains($e->getMessage(), 'bound to a different authentication source')) {
                        throw $e;
                    }
                }

                echo "✅ Scoped multi-IdP candidate resolution, one-time adoption & fail-closed guards verified (Issue #189)\n";
            } finally {
                $this->db->clearResponse('glpi_users');
                $this->db->clearResponse('glpi_useremails');
                \GlpiPlugin\Samlsso\LoginFlow::$throwOnError = false;
            }
        }

        /**
         * Test Issues #208, #212, and #214:
         * - #208: sync_on_login adds changed email with _default_email=-1 and promotes existing secondary email by ID.
         * - #214: catch-all PROFILESID / ENTITY_ID / GROUP_DEFAULT rule actions do not overwrite existing user defaults.
         * - #212: soft-deleted non-IdP trashbin accounts do not block active SAML users, while 'glpi' and own-IdP deleted rows fail closed.
         */
        public function testEmailDefaultPromotionProfileDefaultPreservationAndTrashbinExclusion(): void {
            \GlpiPlugin\Samlsso\LoginFlow::$throwOnError = true;
            try {
                $samlUser = new SamlUser();
                MockConfigEntity::$mockFields[ConfigEntity::ID] = 5;
                MockConfigEntity::$mockFields[ConfigEntity::SYNC_ON_LOGIN] = 1;
                MockConfigEntity::$mockFields[ConfigEntity::USER_JIT] = 0;
                $configEntity = new ConfigEntity(5);

                /**
                 * 1. Issue #208 Case A: Brand-new IdP email sends [-1 => newEmail] + _default_email => -1.
                 */
                $this->db->setResponse('glpi_users', [
                    ['id' => 801, 'name' => 'm.durand', 'authtype' => 4, 'auths_id' => SamlUser::toAuthsId(5), 'is_deleted' => 0, 'is_active' => 1],
                ]);
                $this->db->setResponse('glpi_useremails', [
                    ['id' => 10, 'users_id' => 801, 'email' => 'old@example.com', 'is_default' => 1],
                ]);
                \User::$mockObject->mockUserData = ['id' => 801, 'name' => 'm.durand', 'authtype' => 4, 'auths_id' => SamlUser::toAuthsId(5), 'is_deleted' => 0, 'is_active' => 1];
                \User::$mockObject->mockUpdateCalled = false;
                \User::$mockObject->updatedUserData = null;

                $samlUser->getOrCreateUser($this->getFullUserData('m.durand', 'new@example.com'), $configEntity);
                $payloadA = \User::$mockObject->updatedUserData ?? [];
                if (($payloadA[SamlUser::EMAIL][-1] ?? '') !== 'new@example.com' || ($payloadA[SamlUser::DEFAULT_EMAIL] ?? null) !== -1) {
                    throw new \Exception("Expected [-1 => 'new@example.com'] and _default_email = -1 for changed IdP email (#208).");
                }

                /**
                 * 2. Issue #208 Case B: Existing secondary email (is_default = 0, id = 11) is promoted via [11 => email] + _default_email => 11.
                 */
                $this->db->setResponse('glpi_useremails', [
                    ['id' => 10, 'users_id' => 801, 'email' => 'old@example.com', 'is_default' => 1],
                    ['id' => 11, 'users_id' => 801, 'email' => 'new@example.com', 'is_default' => 0],
                ]);
                \User::$mockObject->mockUpdateCalled = false;
                \User::$mockObject->updatedUserData = null;

                $samlUser->getOrCreateUser($this->getFullUserData('m.durand', 'new@example.com'), $configEntity);
                $payloadB = \User::$mockObject->updatedUserData ?? [];
                if (($payloadB[SamlUser::EMAIL][11] ?? '') !== 'new@example.com' || ($payloadB[SamlUser::DEFAULT_EMAIL] ?? null) !== 11) {
                    throw new \Exception("Expected existing secondary email id=11 to be promoted to _default_email=11 (#208).");
                }

                /**
                 * 3. Issue #214b: Existing technician (profiles_id=6, entities_id=2, groups_id=12) keeps defaults
                 * when a catch-all rule only assigns PROFILESID=1, ENTITY_ID=0, GROUP_DEFAULT=99.
                 */
                \User::$mockObject->mockUserData = [
                    'id'          => 802,
                    'name'        => 'tech_user',
                    'profiles_id' => 6,
                    'entities_id' => 2,
                    'groups_id'   => 12,
                    'is_active'   => 1,
                ];
                \User::$mockObject->mockUpdateCalled = false;
                \User::$mockObject->updatedUserData = null;

                $samlUser->updateUserRights([
                    SamlUser::RULEOUTPUT => [
                        SamlUser::USERSID       => 802,
                        SamlUser::PROFILESID    => 1,
                        SamlUser::ENTITY_ID     => 0,
                        SamlUser::GROUP_DEFAULT => 99,
                    ],
                ]);
                if (\User::$mockObject->mockUpdateCalled) {
                    throw new \Exception("Catch-all PROFILESID/ENTITY_ID/GROUP_DEFAULT rule must NOT clobber existing technician defaults (#214).");
                }

                /**
                 * 4. Issue #212: Soft-deleted local DB_GLPI user sharing email in trashbin must NOT block active SAML user.
                 */
                $this->db->setResponse('glpi_users', [
                    ['id' => 810, 'name' => 'legacy_local', 'authtype' => 1, 'auths_id' => 0, 'is_deleted' => 1, 'is_active' => 0],
                    ['id' => 811, 'name' => 'hq.roma@example.com', 'authtype' => 4, 'auths_id' => SamlUser::toAuthsId(5), 'is_deleted' => 0, 'is_active' => 1],
                ]);
                $this->db->setResponse('glpi_useremails', [
                    ['id' => 20, 'users_id' => 810, 'email' => 'shared@example.com', 'is_default' => 1],
                    ['id' => 21, 'users_id' => 811, 'email' => 'shared@example.com', 'is_default' => 1],
                ]);
                \User::$mockObject->mockUserData = ['id' => 811, 'name' => 'hq.roma@example.com', 'authtype' => 4, 'auths_id' => SamlUser::toAuthsId(5), 'is_deleted' => 0, 'is_active' => 1];

                $resolvedActive = $samlUser->getOrCreateUser($this->getFullUserData('hq.roma@example.com', 'shared@example.com'), $configEntity);
                if ((int)($resolvedActive->fields['id'] ?? 0) !== 811) {
                    throw new \Exception("Soft-deleted local user blocked active SAML user id=811 (#212).");
                }

                /** Soft-deleted 'glpi' super-admin MUST still fail closed unconditionally. */
                $this->db->setResponse('glpi_users', [
                    ['id' => 1, 'name' => 'glpi', 'authtype' => 1, 'auths_id' => 0, 'is_deleted' => 1, 'is_active' => 0],
                ]);
                $this->db->clearResponse('glpi_useremails');
                try {
                    $samlUser->getOrCreateUser($this->getFullUserData('glpi', 'glpi@example.com'), $configEntity);
                    throw new \Exception("Soft-deleted 'glpi' account must still fail closed.");
                } catch (\Exception $e) {
                    if (!str_contains($e->getMessage(), 'uses local GLPI authentication')) {
                        throw $e;
                    }
                }

                /** Soft-deleted own-IdP SAML account MUST hit explicit trashbin restore/purge notice. */
                $this->db->setResponse('glpi_users', [
                    ['id' => 812, 'name' => 'deleted_saml', 'authtype' => 4, 'auths_id' => SamlUser::toAuthsId(5), 'is_deleted' => 1, 'is_active' => 1],
                ]);
                \User::$mockObject->mockUserData = ['id' => 812, 'name' => 'deleted_saml', 'authtype' => 4, 'auths_id' => SamlUser::toAuthsId(5), 'is_deleted' => 1, 'is_active' => 1];
                try {
                    $samlUser->getOrCreateUser($this->getFullUserData('deleted_saml', 'deleted_saml@example.com'), $configEntity);
                    throw new \Exception("Soft-deleted own-IdP SAML account must fail closed with trashbin message.");
                } catch (\Exception $e) {
                    if (!str_contains($e->getMessage(), 'marked deleted')) {
                        throw $e;
                    }
                }

                echo "✅ Default email promotion (#208), existing profile default preservation (#214), and trashbin collision rules (#212) verified\n";
            } finally {
                $this->db->clearResponse('glpi_users');
                $this->db->clearResponse('glpi_useremails');
                \GlpiPlugin\Samlsso\LoginFlow::$throwOnError = false;
            }
        }
    }
}

namespace {
    /**
     * Executes the UserProvisioningTest test suite.
     */
    $test = new GlpiPlugin\Samlsso\Tests\UserProvisioningTest();
    try {
        $test->testExistingUserByName();
        $test->testJitUserCreation();
        $test->testJitDisabledRespectsIdpConfig();
        $test->testUpdateUserRights();
        $test->testRuleActionsHaveHandlers();
        $test->testSyncOnLogin();
        $test->testSyncOnLoginTraceLogging();
        $test->testSyncOnLoginCaseInsensitiveEmail();
        $test->testSyncOnLoginDoesNotOverwriteWithEmptyClaims();
        $test->testAdditiveProfileAssignments();
        $test->testProfileAndEntityAssignmentDefaultsAndRootCleanup();
        $test->testIdempotentUserDefaultsNoLogWarning();
        $test->testLocalAccountLinkingBlocked();
        $test->testSyncUserFieldsProtectsSensitiveFields();
        $test->testSyncUserFieldsRegistrationNumberAndSyntheticStripping();
        $test->testScopedMultiIdpCandidateResolutionAndLocalCollisionBlock();
        $test->testEmailDefaultPromotionProfileDefaultPreservationAndTrashbinExclusion();
        $test = null;
    } catch (\Exception $e) {
        echo "\n❌ Test Failed: " . $e->getMessage() . "\n";
        exit(1);
    }
}
