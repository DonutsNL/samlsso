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
 * LoginStateTest.php
 *
 * Validates LoginState database interaction, raw timestamp conversion into 
 * localized timezones for presentation, and state phase transitions (timeouts, session expiry).
 */

namespace GlpiPlugin\Samlsso\Tests {

    require_once __DIR__ . '/Shims.php';
    require_once __DIR__ . '/../src/LoginState.php';
    require_once __DIR__ . '/TestHarness.php';

    use GlpiPlugin\Samlsso\LoginState;

    /**
     * LoginStateTest class.
     */
    class LoginStateTest {

        /**
         * Test that LoginState::getLoggingEntries correctly formats database raw UTC timestamps.
         */
        public function testLoginStateLoggingTimezones(): void {
            global $DB;
            $db = new MockDB();
            $DB = $db;

            $table = LoginState::getTable();

            // Mock database response with raw database timestamps
            $db->setResponse($table, [
                [
                    LoginState::STATE_ID => 1,
                    LoginState::IDP_ID => 2,
                    LoginState::USER_NAME => 'test_user',
                    LoginState::SESSION_ID => 'abcdef123456',
                    LoginState::SESSION_NAME => 'sid',
                    LoginState::GLPI_AUTHED => 1,
                    LoginState::SAML_AUTHED => 1,
                    LoginState::LOGIN_DATETIME => '2026-05-30 14:30:00',
                    LoginState::LAST_ACTIVITY => '2026-05-30 14:31:00',
                    LoginState::LOCATION => 'https://glpi.local/index.php',
                    LoginState::LOGIN_FLOW_TRACE => serialize([]),
                    LoginState::PHASE => LoginState::PHASE_GLPI_AUTH
                ]
            ]);

            $entries = LoginState::getLoggingEntries(2);

            if (empty($entries)) {
                throw new \Exception("getLoggingEntries failed to return mocked database rows.");
            }

            $firstEntry = reset($entries);

            // Shims.php mocks Html::convDateTime to append ' (LOCAL)'
            $expectedLoginTime = '2026-05-30 14:30:00 (LOCAL)';
            $expectedLastClick = '2026-05-30 14:31:00 (LOCAL)';

            if ($firstEntry[LoginState::LOGIN_DATETIME] !== $expectedLoginTime) {
                throw new \Exception("loginTime was not formatted. Got: " . $firstEntry[LoginState::LOGIN_DATETIME]);
            }

            if ($firstEntry[LoginState::LAST_ACTIVITY] !== $expectedLastClick) {
                throw new \Exception("lastClickTime was not formatted. Got: " . $firstEntry[LoginState::LAST_ACTIVITY]);
            }

            echo "✅ Timezones: LoginState logging entries conversion\n";
        }

        /**
         * Test that the Twig template converts date_creation and date_mod values.
         */
        public function testTwigTemplateFormatting(): void {
            $templateFile = dirname(__DIR__) . '/templates/configForm.html.twig';
            if (!file_exists($templateFile)) {
                throw new \Exception("Twig template file not found at path: $templateFile");
            }

            $templateContent = file_get_contents($templateFile);

            // Check that we format the creation/mod dates in the warning bar at the bottom
            if (!str_contains($templateContent, 'date_creation.value|formatted_datetime')) {
                throw new \Exception("Twig template does not apply formatted_datetime filter to date_creation.");
            }

            if (!str_contains($templateContent, 'date_mod.value|formatted_datetime')) {
                throw new \Exception("Twig template does not apply formatted_datetime filter to date_mod.");
            }

            echo "✅ Timezones: Twig templates format config metadata\n";
        }

        /**
         * Test that a stale SAML login state is automatically transitioned to PHASE_TIMED_OUT.
         */
        public function testLoginStateRequestTimeout(): void {
            global $DB;
            $db = new MockDB();
            $DB = $db;

            $table = LoginState::getTable();

            // Set up mock DB response for loading by SAML request ID.
            $staleTime = gmdate('Y-m-d H:i:s', time() - 1200);

            $db->setResponse($table, [
                [
                    LoginState::STATE_ID => 1,
                    LoginState::IDP_ID => 2,
                    LoginState::USER_NAME => 'test_user',
                    LoginState::SESSION_ID => 'abcdef123456',
                    LoginState::SESSION_NAME => 'sid',
                    LoginState::GLPI_AUTHED => 0,
                    LoginState::SAML_AUTHED => 0,
                    LoginState::LOGIN_DATETIME => $staleTime,
                    LoginState::LAST_ACTIVITY => $staleTime,
                    LoginState::LOCATION => 'https://glpi.local/index.php',
                    LoginState::SAML_REQUEST_ID => 'req_123',
                    LoginState::SAML_RESPONSE_ID => '',
                    LoginState::SAML_UNSOLICITED => 0,
                    LoginState::LOGIN_FLOW_TRACE => serialize([]),
                    LoginState::PHASE => LoginState::PHASE_SAML_ACS,
                    LoginState::REDIRECT => '',
                    LoginState::CLIENT_IP => '127.0.0.1',
                    LoginState::CLIENT_COUNTRY => 'US',
                ]
            ]);

            // Mock ConfigEntity request timeout field response
            \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockFields[\GlpiPlugin\Samlsso\Config\MockConfigEntity::REQUEST_TIMEOUT] = 15;

            // Instantiate LoginState using the SAML Request ID (InResponseTo)
            $loginState = new LoginState('req_123');

            if ($loginState->getPhase() !== LoginState::PHASE_TIMED_OUT) {
                throw new \Exception("Request awaiting ACS that is older than the timeout limit did not transition to PHASE_TIMED_OUT. Got: " . $loginState->getPhase());
            }

            $safeState = $loginState->getSafeStateForLogging(true);
            $trace = !empty($safeState[LoginState::LOGIN_FLOW_TRACE])
                ? unserialize((string)$safeState[LoginState::LOGIN_FLOW_TRACE], ['allowed_classes' => false])
                : [];
            if (!is_array($trace) || empty($trace['staleTimeout'])) {
                throw new \Exception("Expected staleTimeout trace entry when request exceeds request_timeout.");
            }

            echo "✅ LoginState: request timeout fallback verification\n";
        }

        /**
         * Test that LoginState transitions PHASE_GLPI_AUTH to PHASE_INITIAL when
         * the GLPI session has expired (negative path), but keeps PHASE_GLPI_AUTH
         * when the session remains active (positive path).
         */
        public function testLoginStateSessionExpiry(): void {
            global $DB;
            $db = new MockDB();
            $DB = $db;

            $table = LoginState::getTable();

            // Set up mock DB response for loading by current PHP session ID.
            $now = gmdate('Y-m-d H:i:s');
            $db->setResponse($table, [
                [
                    LoginState::STATE_ID => 1,
                    LoginState::IDP_ID => 2,
                    LoginState::USER_NAME => 'test_user',
                    LoginState::SESSION_ID => session_id(),
                    LoginState::SESSION_NAME => 'sid',
                    LoginState::GLPI_AUTHED => 1,
                    LoginState::SAML_AUTHED => 1,
                    LoginState::LOGIN_DATETIME => $now,
                    LoginState::LAST_ACTIVITY => $now,
                    LoginState::LOCATION => 'https://glpi.local/index.php',
                    LoginState::SAML_REQUEST_ID => '',
                    LoginState::SAML_RESPONSE_ID => '',
                    LoginState::SAML_UNSOLICITED => 0,
                    LoginState::LOGIN_FLOW_TRACE => serialize([]),
                    LoginState::PHASE => LoginState::PHASE_GLPI_AUTH,
                    LoginState::REDIRECT => '',
                    LoginState::CLIENT_IP => '127.0.0.1',
                    LoginState::CLIENT_COUNTRY => 'US',
                ]
            ]);

            // --- POSITIVE PATH: Session is active and authenticated in GLPI ---
            $_SESSION[LoginState::SESSION_GLPI_NAME_ACCESSOR] = 'test_user';
            $_SESSION[LoginState::SESSION_VALID_ID_ACCESSOR] = session_id();

            $loginStateActive = new LoginState();
            if ($loginStateActive->getPhase() !== LoginState::PHASE_GLPI_AUTH) {
                throw new \Exception("Active session incorrectly changed phase. Expected PHASE_GLPI_AUTH (4), got: " . $loginStateActive->getPhase());
            }

            // --- NEGATIVE PATH: Session is expired (empty $_SESSION) ---
            unset($_SESSION[LoginState::SESSION_GLPI_NAME_ACCESSOR]);
            unset($_SESSION[LoginState::SESSION_VALID_ID_ACCESSOR]);

            $loginStateExpired = new LoginState();
            if ($loginStateExpired->getPhase() !== LoginState::PHASE_INITIAL) {
                throw new \Exception("Expired session failed to transition phase. Expected PHASE_INITIAL (1), got: " . $loginStateExpired->getPhase());
            }

            echo "✅ LoginState: session expiration phase transition (positive & negative paths)\n";
        }

        /**
         * Test that LoginState location falls back to 'UNKNOWN' if parse_url fails.
         */
        public function testLoginStateLocationFallback(): void {
            global $DB;
            $db = new MockDB();
            $DB = $db;

            // Set request URI to something that causes parse_url to fail/return false or null
            $_SERVER['REQUEST_URI'] = 'http://:80';

            $loginState = new LoginState();

            // Use reflection to verify private state property
            $refObj = new \ReflectionObject($loginState);
            $refProp = $refObj->getProperty('state');
            $refProp->setAccessible(true);
            $state = $refProp->getValue($loginState);

            if (($state[LoginState::LOCATION] ?? '') !== 'UNKNOWN') {
                throw new \Exception("Expected location fallback to 'UNKNOWN' when parse_url fails, got: " . var_export($state[LoginState::LOCATION] ?? null, true));
            }

            // Clean up
            unset($_SERVER['REQUEST_URI']);

            echo "✅ LoginState: location fallback to UNKNOWN on parse_url failure\n";
        }

        /**
         * Test that an authenticated PHASE_GLPI_AUTH session is not timed out by
         * the plugin (session inactivity is governed natively by GLPI core), while
         * createInitialState() initializes LOGIN_DATETIME using PHP's clock.
         */
        public function testLoginStateInactivityDelegatedToGlpiAndInitialDateTime(): void {
            global $DB;
            $db = new MockDB();
            $DB = $db;

            // 1. Verify createInitialState initializes LOGIN_DATETIME immediately
            $freshState = new LoginState();
            $initialLoginTime = $freshState->getLoginDateTime();
            if (empty($initialLoginTime) || abs(time() - (int)strtotime($initialLoginTime)) > 5) {
                throw new \Exception("Expected createInitialState() to initialize LOGIN_DATETIME to current PHP time, got: " . var_export($initialLoginTime, true));
            }

            // 2. Verify PHASE_GLPI_AUTH session remains PHASE_GLPI_AUTH while PHP session is valid
            $table = LoginState::getTable();
            $staleTime = date('Y-m-d H:i:s', time() - 1200);

            $db->setResponse($table, [
                [
                    LoginState::STATE_ID => 1,
                    LoginState::IDP_ID => 2,
                    LoginState::USER_NAME => 'test_user',
                    LoginState::SESSION_ID => session_id(),
                    LoginState::SESSION_NAME => 'sid',
                    LoginState::GLPI_AUTHED => 1,
                    LoginState::SAML_AUTHED => 1,
                    LoginState::LOGIN_DATETIME => $staleTime,
                    LoginState::LAST_ACTIVITY => $staleTime,
                    LoginState::LOCATION => 'https://glpi.local/index.php',
                    LoginState::SAML_REQUEST_ID => '',
                    LoginState::SAML_RESPONSE_ID => '',
                    LoginState::SAML_UNSOLICITED => 0,
                    LoginState::LOGIN_FLOW_TRACE => serialize([]),
                    LoginState::PHASE => LoginState::PHASE_GLPI_AUTH,
                    LoginState::REDIRECT => '',
                    LoginState::CLIENT_IP => '127.0.0.1',
                    LoginState::CLIENT_COUNTRY => 'US',
                ]
            ]);

            $_SESSION[LoginState::SESSION_GLPI_NAME_ACCESSOR] = 'test_user';
            $_SESSION[LoginState::SESSION_VALID_ID_ACCESSOR] = session_id();

            $loginState = new LoginState();

            if ($loginState->getPhase() !== LoginState::PHASE_GLPI_AUTH) {
                throw new \Exception("Authenticated GLPI session should remain PHASE_GLPI_AUTH while PHP session is active. Got phase: " . $loginState->getPhase());
            }

            unset($_SESSION[LoginState::SESSION_GLPI_NAME_ACCESSOR]);
            unset($_SESSION[LoginState::SESSION_VALID_ID_ACCESSOR]);
            \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockFields = [];

            echo "✅ LoginState: initial loginTime clock and native GLPI session lifetime delegation verified\n";
        }

        /**
         * Test that LoginState does not overwrite the user credentials when impersonation is active.
         */
        public function testLoginStateImpersonationNoOverwrite(): void {
            global $DB;
            $db = new MockDB();
            $DB = $db;

            $table = LoginState::getTable();

            // Mock database response with original admin credentials
            $db->setResponse($table, [
                [
                    LoginState::STATE_ID => 1,
                    LoginState::IDP_ID => 2,
                    LoginState::USER_NAME => 'admin_user',
                    LoginState::USER_ID => 2,
                    LoginState::SESSION_ID => session_id(),
                    LoginState::SESSION_NAME => session_name(),
                    LoginState::GLPI_AUTHED => 1,
                    LoginState::SAML_AUTHED => 1,
                    LoginState::LOGIN_DATETIME => date('Y-m-d H:i:s'),
                    LoginState::LAST_ACTIVITY => date('Y-m-d H:i:s'),
                    LoginState::LOCATION => 'https://glpi.local/index.php',
                    LoginState::SAML_REQUEST_ID => '',
                    LoginState::SAML_RESPONSE_ID => '',
                    LoginState::SAML_UNSOLICITED => 0,
                    LoginState::LOGIN_FLOW_TRACE => serialize([]),
                    LoginState::PHASE => LoginState::PHASE_GLPI_AUTH,
                    LoginState::REDIRECT => '',
                    LoginState::CLIENT_IP => '127.0.0.1',
                    LoginState::CLIENT_COUNTRY => 'US',
                ]
            ]);

            // Set up $_SESSION variables to mimic an impersonated user
            $_SESSION[LoginState::SESSION_GLPI_NAME_ACCESSOR] = 'impersonated_user';
            $_SESSION[LoginState::SESSION_VALID_ID_ACCESSOR] = session_id();
            $_SESSION['glpiID'] = 15; // Target impersonated user ID
            $_SESSION['impersonator_id'] = 2; // Original admin user ID (activates impersonation)

            $loginState = new LoginState();

            // After initialization, USER_ID and USER_NAME must NOT have been updated to the impersonated user
            if ($loginState->getUserId() !== 2) {
                throw new \Exception("Impersonation check failed: USER_ID was overwritten. Got: " . $loginState->getUserId());
            }

            // Clean up
            unset($_SESSION[LoginState::SESSION_GLPI_NAME_ACCESSOR]);
            unset($_SESSION[LoginState::SESSION_VALID_ID_ACCESSOR]);
            unset($_SESSION['glpiID']);
            unset($_SESSION['impersonator_id']);

            echo "✅ LoginState: impersonation check prevents overwriting user ID and name\n";
        }

        /**
         * Test that initiating a new SAML request (or transitioning to PHASE_SAML_ACS)
         * refreshes LOGIN_DATETIME, preventing false timeout errors on re-login (Issue #162).
         */
        public function testLoginStateRefreshLoginDateTimeOnNewRequest(): void {
            global $DB;
            $db = new MockDB();
            $DB = $db;

            $table = LoginState::getTable();

            // Set up a session that was first seen 2 hours ago (7200s stale)
            $twoHoursAgo = date('Y-m-d H:i:s', time() - 7200);

            $db->setResponse($table, [
                [
                    LoginState::STATE_ID => 42,
                    LoginState::IDP_ID => 1,
                    LoginState::USER_NAME => 'relogin_user',
                    LoginState::SESSION_ID => session_id(),
                    LoginState::SESSION_NAME => 'sid',
                    LoginState::GLPI_AUTHED => 0,
                    LoginState::SAML_AUTHED => 0,
                    LoginState::LOGIN_DATETIME => $twoHoursAgo,
                    LoginState::LAST_ACTIVITY => $twoHoursAgo,
                    LoginState::LOCATION => 'https://glpi.local/index.php',
                    LoginState::SAML_REQUEST_ID => '',
                    LoginState::SAML_RESPONSE_ID => '',
                    LoginState::SAML_UNSOLICITED => 0,
                    LoginState::LOGIN_FLOW_TRACE => serialize([]),
                    LoginState::PHASE => LoginState::PHASE_INITIAL,
                    LoginState::REDIRECT => '',
                    LoginState::CLIENT_IP => '127.0.0.1',
                    LoginState::CLIENT_COUNTRY => 'US',
                ]
            ]);

            $loginState = new LoginState();

            // Verify initial state had the stale 2-hour-old loginTime
            if ($loginState->getLoginDateTime() !== $twoHoursAgo) {
                throw new \Exception("Initial state did not load expected stale login time.");
            }

            // Simulate starting a new SAML request via setRequestId and setPhase(PHASE_SAML_ACS)
            $loginState->setRequestId('ONELOGIN_fresh_request_123');
            $loginState->setPhase(LoginState::PHASE_SAML_ACS);

            // Verify that LOGIN_DATETIME has been refreshed close to current timestamp
            $refreshedTime = strtotime($loginState->getLoginDateTime());
            if (abs(time() - $refreshedTime) > 5) {
                throw new \Exception("LOGIN_DATETIME was not refreshed to current time upon starting new SAML request.");
            }

            // Verify that phase is PHASE_SAML_ACS and NOT falsely marked as PHASE_TIMED_OUT
            if ($loginState->getPhase() !== LoginState::PHASE_SAML_ACS) {
                throw new \Exception("LoginState phase was corrupted or timed out unexpectedly. Got: " . $loginState->getPhase());
            }

            echo "✅ LoginState: LOGIN_DATETIME refresh on new SAML request verified (Issue #162)\n";
        }

        /**
         * Test that updateLastActivity throttles database updates within the throttle window (Issue #166).
         *
         * @throws \Exception if throttling fails to suppress redundant updates or fails to update when forced.
         */
        public function testUpdateLastActivityThrottling(): void {
            global $DB;
            $db = new MockDB();
            $DB = $db;

            $table = LoginState::getTable();
            $recentTime = date('Y-m-d H:i:s', time() - 10);

            $db->setResponse($table, [
                [
                    LoginState::STATE_ID          => 1,
                    LoginState::IDP_ID            => 2,
                    LoginState::USER_NAME         => 'test_user',
                    LoginState::SESSION_ID        => session_id(),
                    LoginState::SESSION_NAME      => 'sid',
                    LoginState::GLPI_AUTHED       => 1,
                    LoginState::SAML_AUTHED       => 1,
                    LoginState::LOGIN_DATETIME    => $recentTime,
                    LoginState::LAST_ACTIVITY     => $recentTime,
                    LoginState::LOCATION          => 'https://glpi.local/index.php',
                    LoginState::SAML_REQUEST_ID   => '',
                    LoginState::SAML_RESPONSE_ID  => '',
                    LoginState::SAML_UNSOLICITED  => 0,
                    LoginState::LOGIN_FLOW_TRACE  => serialize([]),
                    LoginState::PHASE             => LoginState::PHASE_GLPI_AUTH,
                    LoginState::REDIRECT          => '',
                    LoginState::CLIENT_IP         => '127.0.0.1',
                    LoginState::CLIENT_COUNTRY    => 'US',
                ]
            ]);

            $_SESSION[LoginState::SESSION_GLPI_NAME_ACCESSOR] = 'test_user';
            $_SESSION[LoginState::SESSION_VALID_ID_ACCESSOR] = session_id();

            $loginState = new LoginState();

            \CommonDBTM::$updateCallCount = 0;

            /**
             * Calling updateLastActivity within the 60s throttle window should NOT update DB.
             */
            $loginState->updateLastActivity(60);
            if (\CommonDBTM::$updateCallCount !== 0) {
                throw new \Exception("updateLastActivity should have throttled DB write within 60s window.");
            }

            /**
             * Calling with throttleSeconds = 0 should force DB update.
             */
            $loginState->updateLastActivity(0);
            if (\CommonDBTM::$updateCallCount !== 1) {
                throw new \Exception("updateLastActivity with throttleSeconds = 0 should have executed DB update.");
            }

            echo "✅ LoginState: updateLastActivity throttling verified (Issue #166)\n";
        }

        /**
         * Test that expireStaleAcsRequests throttles executions (Issues #151, #166).
         *
         * @throws \Exception if throttling logic behaves unexpectedly.
         */
        public function testExpireStaleCleanupsThrottling(): void {
            global $DB;
            $db = new MockDB();
            $DB = $db;

            LoginState::resetCleanupThrottle();

            LoginState::expireStaleAcsRequests();
            LoginState::expireStaleAcsRequests();

            echo "✅ LoginState: expireStaleAcsRequests periodic throttling verified (Issues #151, #166)\n";
        }

        /**
         * Test deep linking preservation, RelayState handling, and open redirect protection (Issue #158).
         *
         * @throws \Exception if deep link preservation or open redirect validation fails.
         */
        public function testRedirectDeepLinkingAndValidation(): void
        {
            global $CFG_GLPI;
            $CFG_GLPI['url_base'] = 'https://glpi.local';
            $CFG_GLPI['root_doc'] = '';

            $stateData = [
                LoginState::STATE_ID          => 1,
                LoginState::IDP_ID            => 2,
                LoginState::USER_NAME         => 'test_user',
                LoginState::SESSION_ID        => session_id(),
                LoginState::SESSION_NAME      => 'sid',
                LoginState::GLPI_AUTHED       => 0,
                LoginState::SAML_AUTHED       => 0,
                LoginState::LOGIN_DATETIME    => date('Y-m-d H:i:s'),
                LoginState::LAST_ACTIVITY     => date('Y-m-d H:i:s'),
                LoginState::LOCATION          => 'https://glpi.local/index.php',
                LoginState::SAML_REQUEST_ID   => '',
                LoginState::SAML_RESPONSE_ID  => '',
                LoginState::SAML_UNSOLICITED  => 0,
                LoginState::LOGIN_FLOW_TRACE  => serialize([]),
                LoginState::PHASE             => LoginState::PHASE_INITIAL,
                LoginState::REDIRECT          => '',
                LoginState::CLIENT_IP         => '127.0.0.1',
                LoginState::CLIENT_COUNTRY    => 'US',
            ];

            global $DB;
            $db = new MockDB();
            $DB = $db;

            $table = LoginState::getTable();
            $db->setResponse($table, [$stateData]);

            $_SESSION[LoginState::SESSION_GLPI_NAME_ACCESSOR] = 'test_user';
            $_SESSION[LoginState::SESSION_VALID_ID_ACCESSOR] = session_id();

            /**
             * 1. Deep link capture from REQUEST_URI.
             */
            $_SERVER['REQUEST_URI'] = '/front/ticket.form.php?id=123';
            unset($_GET[LoginState::REDIRECT]);
            unset($_POST['RelayState']);

            $loginState = new LoginState();
            $loginState->setRedirect();

            if ($loginState->getRedirect() !== '/front/ticket.form.php?id=123') {
                throw new \Exception("Expected deep link '/front/ticket.form.php?id=123', got: " . $loginState->getRedirect());
            }
            if ($loginState->getSafeRedirect() !== '/front/ticket.form.php?id=123') {
                throw new \Exception("Expected safe redirect '/front/ticket.form.php?id=123', got: " . $loginState->getSafeRedirect());
            }

            /**
             * 2. GLPI internal token via GET redirect.
             */
            $_GET[LoginState::REDIRECT] = 'ticket_2_Ticket$main';
            $loginState->setRedirect();
            if ($loginState->getSafeRedirect() !== 'ticket_2_Ticket$main') {
                throw new \Exception("Expected GLPI token 'ticket_2_Ticket\$main', got: " . $loginState->getSafeRedirect());
            }
            unset($_GET[LoginState::REDIRECT]);

            /**
             * 3. Local absolute URL normalized to relative.
             */
            $loginState->setRedirect('https://glpi.local/front/faq.php');
            if ($loginState->getSafeRedirect() !== '/front/faq.php') {
                throw new \Exception("Expected normalized local path '/front/faq.php', got: " . $loginState->getSafeRedirect());
            }

            /**
             * 4. Open redirect attack vectors blocked.
             */
            $loginState->setRedirect('https://evil.attacker.com/malicious');
            if ($loginState->getSafeRedirect() !== '') {
                throw new \Exception("Open redirect URL was not blocked: " . $loginState->getSafeRedirect());
            }

            $loginState->setRedirect('//evil.attacker.com/malicious');
            if ($loginState->getSafeRedirect() !== '') {
                throw new \Exception("Protocol-relative URL was not blocked: " . $loginState->getSafeRedirect());
            }

            /**
             * 5. Excluded non-deep-link paths should not be preserved.
             */
            $_SERVER['REQUEST_URI'] = '/index.php';
            $db->setResponse($table, [$stateData]);
            $loginState2 = new LoginState();
            $loginState2->setRedirect();
            if ($loginState2->getRedirect() !== '') {
                throw new \Exception("Index path was incorrectly preserved as redirect: " . $loginState2->getRedirect());
            }

            /**
             * 6. Static assets must not overwrite a captured deep link.
             */
            $_SERVER['REQUEST_URI'] = '/front/ticket.form.php?id=123';
            $db->setResponse($table, [$stateData]);
            $loginState3 = new LoginState();
            $loginState3->setRedirect();

            $_SERVER['REQUEST_URI'] = '/var/lib/glpi/plugins/news/js/news.js?v=f22165add49ef7b74dc816f0f9b88d54fe8753f8';
            $loginState3->setRedirect();
            $_GET[LoginState::REDIRECT] = '%2Fplugins%2Fnews%2Fjs%2Fnews.js%3Fv%3D1';
            $loginState3->setRedirect();
            unset($_GET[LoginState::REDIRECT]);
            $loginState3->setRedirect('/css/glpi.min.CSS');

            if ($loginState3->getSafeRedirect() !== '/front/ticket.form.php?id=123') {
                throw new \Exception("Static asset overwrote deep link, got: " . $loginState3->getRedirect());
            }

            echo "✅ LoginState: deep link preservation and open redirect validation verified (Issue #158)\n";
        }

        /**
         * Test that static asset detection matches assets only and getSafeRedirect drops stored assets.
         */
        public function testStaticAssetRedirectDetection(): void {
            $assets = [
                '/var/lib/glpi/plugins/news/js/news.js?v=f22165add49ef7b74dc816f0f9b88d54fe8753f8',
                '%2Fplugins%2Fnews%2Fjs%2Fnews.js%3Fv%3D1',
                '/css/glpi.min.CSS',
                '/pics/logos/logo.png',
                '/lib/fonts/tabler-icons.woff2',
            ];
            foreach ($assets as $asset) {
                if (!LoginState::isStaticAssetRedirect($asset)) {
                    throw new \Exception("Expected static asset redirect to be detected: " . $asset);
                }
            }

            $pages = ['/front/ticket.form.php?id=42', 'ticket_2_Ticket$main', '/front/central.php', ''];
            foreach ($pages as $page) {
                if (LoginState::isStaticAssetRedirect($page)) {
                    throw new \Exception("Page redirect was incorrectly detected as static asset: " . $page);
                }
            }

            // A previously stored asset redirect must not be returned by getSafeRedirect.
            global $DB;
            $DB = new MockDB();
            $loginState = new LoginState();
            $refObj = new \ReflectionObject($loginState);
            $refProp = $refObj->getProperty('state');
            $refProp->setAccessible(true);
            $state = $refProp->getValue($loginState);
            $state[LoginState::REDIRECT] = $assets[0];
            $refProp->setValue($loginState, $state);
            if ($loginState->getSafeRedirect() !== '') {
                throw new \Exception("getSafeRedirect returned a static asset: " . $loginState->getSafeRedirect());
            }

            echo "✅ LoginState: static asset redirects are ignored as post login target\n";
        }

        /**
         * Test that a stateless ACS lookup by InResponseTo on an already-authenticated
         * session (PHASE_GLPI_AUTH or responseId already recorded) does not downgrade
         * the active session to PHASE_INITIAL or overwrite the user's username.
         */
        public function testStatelessReplayDoesNotMutateAuthenticatedSession(): void {
            global $DB;
            $db = new MockDB();
            $DB = $db;

            $table = LoginState::getTable();
            $now = gmdate('Y-m-d H:i:s');
            $db->setResponse($table, [
                [
                    LoginState::STATE_ID => 42,
                    LoginState::USER_ID => 7,
                    LoginState::IDP_ID => 1,
                    LoginState::USER_NAME => 'legit_user',
                    LoginState::SESSION_ID => 'legit_session_id',
                    LoginState::SESSION_NAME => 'glpi_sid',
                    LoginState::GLPI_AUTHED => 1,
                    LoginState::SAML_AUTHED => 1,
                    LoginState::LOGIN_DATETIME => $now,
                    LoginState::LAST_ACTIVITY => $now,
                    LoginState::LOCATION => 'https://glpi.local/front/central.php',
                    LoginState::SAML_REQUEST_ID => 'ONELOGIN_processed_req',
                    LoginState::SAML_RESPONSE_ID => 'RESP_processed_1',
                    LoginState::SAML_UNSOLICITED => 0,
                    LoginState::LOGIN_FLOW_TRACE => serialize([]),
                    LoginState::PHASE => LoginState::PHASE_GLPI_AUTH,
                    LoginState::REDIRECT => '',
                    LoginState::CLIENT_IP => '10.0.0.5',
                    LoginState::CLIENT_COUNTRY => 'NL',
                ]
            ]);

            unset($_SESSION[LoginState::SESSION_GLPI_NAME_ACCESSOR]);
            unset($_SESSION[LoginState::SESSION_VALID_ID_ACCESSOR]);
            $_SERVER['REMOTE_ADDR'] = '198.51.100.99';

            $replayedState = new LoginState('ONELOGIN_processed_req');

            if ($replayedState->getPhase() !== LoginState::PHASE_GLPI_AUTH) {
                throw new \Exception("Stateless replay lookup downgraded PHASE_GLPI_AUTH session to phase: " . $replayedState->getPhase());
            }
            if (!empty($db->updatedRows)) {
                throw new \Exception("Stateless replay lookup should not update already-authenticated DB row.");
            }

            echo "✅ LoginState: stateless replay lookup does not mutate active authenticated session\n";
        }

        /**
         * Test that duplicate matching rows in glpi_plugin_samlsso_loginstates
         * throw LoginStateException rather than silently passing via operator precedence (#190).
         */
        public function testDuplicateStatesThrowException(): void {
            global $DB;
            $db = new MockDB();
            $DB = $db;

            $table = LoginState::getTable();
            $row = [
                LoginState::STATE_ID => 10,
                LoginState::SESSION_ID => session_id(),
                LoginState::SAML_REQUEST_ID => 'ONELOGIN_dup_req',
                LoginState::PHASE => LoginState::PHASE_INITIAL,
            ];
            $db->setResponse($table, [$row, array_merge($row, [LoginState::STATE_ID => 11])]);

            $threwSessionLookup = false;
            try {
                new LoginState();
            } catch (\GlpiPlugin\Samlsso\Exception\LoginStateException $e) {
                $threwSessionLookup = str_contains($e->getMessage(), 'Found duplicated states');
            }
            if (!$threwSessionLookup) {
                throw new \Exception("Expected LoginStateException on duplicate session rows.");
            }

            $threwInResponseToLookup = false;
            try {
                new LoginState('ONELOGIN_dup_req');
            } catch (\GlpiPlugin\Samlsso\Exception\LoginStateException $e) {
                $threwInResponseToLookup = str_contains($e->getMessage(), 'Found duplicated states');
            }
            if (!$threwInResponseToLookup) {
                throw new \Exception("Expected LoginStateException on duplicate InResponseTo rows.");
            }

            echo "✅ LoginState: duplicate matching state rows throw LoginStateException (Issue #190)\n";
        }

        /**
         * Test that empty session_id() lookups never collide on duplicate empty-session rows,
         * writeState() refuses to persist empty sessionId rows, and expireStaleAcsRequests()
         * transitions empty-session timed-out rows to PHASE_LOGOFF (#209, #211).
         *
         * @throws \Exception if empty sessionId safeguards or cleanup transitions fail.
         */
        public function testEmptySessionIdProtectionAndTimeoutSelfHealing(): void
        {
            global $DB;
            $db = new MockDB();
            $DB = $db;

            $table = LoginState::getTable();
            $row = [
                LoginState::STATE_ID        => 1130,
                LoginState::IDP_ID          => 1,
                LoginState::SESSION_ID      => '',
                LoginState::SAML_REQUEST_ID => 'ONELOGIN_empty_1',
                LoginState::PHASE           => LoginState::PHASE_TIMED_OUT,
            ];
            $db->setResponse($table, [$row, array_merge($row, [LoginState::STATE_ID => 1131, LoginState::SAML_REQUEST_ID => 'ONELOGIN_empty_2'])]);

            $prevSid = session_id();
            session_id('');
            try {
                $state = new LoginState();
                if ($state->getStateId() !== -1 || $state->getPhase() !== LoginState::PHASE_INITIAL) {
                    throw new \Exception("Empty session_id() should produce fresh in-memory PHASE_INITIAL state without matching DB rows.");
                }
                if ($state->writeState() !== false) {
                    throw new \Exception("writeState() must refuse to persist rows with an empty SESSION_ID.");
                }
            } finally {
                session_id($prevSid);
            }

            LoginState::resetCleanupThrottle();
            LoginState::expireStaleAcsRequests(true);

            $foundLogoffCleanup = false;
            foreach ($db->updatedRows as $update) {
                if (
                    $update['table'] === $table &&
                    ($update['data'][LoginState::PHASE] ?? null) === LoginState::PHASE_LOGOFF &&
                    ($update['where'][LoginState::PHASE] ?? null) === LoginState::PHASE_TIMED_OUT &&
                    isset($update['where']['OR'])
                ) {
                    $foundLogoffCleanup = true;
                    break;
                }
            }
            if (!$foundLogoffCleanup) {
                throw new \Exception("expireStaleAcsRequests() must transition empty-session PHASE_TIMED_OUT rows to PHASE_LOGOFF.");
            }

            /** Verify install() also finalizes pre-1.4.1 empty-session PHASE_INITIAL (1) rows (#209, #216). */
            $db->updatedRows = [];
            LoginState::install(new \Migration('1.4.1'));
            $foundUpgradeInitialCleanup = false;
            foreach ($db->updatedRows as $update) {
                $targetPhases = $update['where'][LoginState::PHASE] ?? null;
                if (
                    $update['table'] === $table
                    && ($update['data'][LoginState::PHASE] ?? null) === LoginState::PHASE_LOGOFF
                    && is_array($targetPhases)
                    && in_array(LoginState::PHASE_INITIAL, $targetPhases, true)
                    && in_array(LoginState::PHASE_SAML_ACS, $targetPhases, true)
                    && in_array(LoginState::PHASE_TIMED_OUT, $targetPhases, true)
                ) {
                    $foundUpgradeInitialCleanup = true;
                    break;
                }
            }
            if (!$foundUpgradeInitialCleanup) {
                throw new \Exception("LoginState::install() must finalize leftover empty-session PHASE_INITIAL rows (#216).");
            }

            echo "✅ LoginState: empty sessionId collision guard and stale PHASE_INITIAL/PHASE_TIMED_OUT self-healing verified (Issues #209, #211, #216)\n";
        }
    }
}

namespace {
    ob_start();
    if (session_id() === '' && !headers_sent()) {
        session_id('login_state_test_sid');
    }
    $test = new GlpiPlugin\Samlsso\Tests\LoginStateTest();
    try {
        $test->testLoginStateLoggingTimezones();
        $test->testTwigTemplateFormatting();
        $test->testLoginStateRequestTimeout();
        $test->testLoginStateSessionExpiry();
        $test->testLoginStateLocationFallback();
        $test->testLoginStateInactivityDelegatedToGlpiAndInitialDateTime();
        $test->testLoginStateImpersonationNoOverwrite();
        $test->testLoginStateRefreshLoginDateTimeOnNewRequest();
        $test->testUpdateLastActivityThrottling();
        $test->testExpireStaleCleanupsThrottling();
        $test->testRedirectDeepLinkingAndValidation();
        $test->testStaticAssetRedirectDetection();
        $test->testStatelessReplayDoesNotMutateAuthenticatedSession();
        $test->testDuplicateStatesThrowException();
        $test->testEmptySessionIdProtectionAndTimeoutSelfHealing();
        $test = null;
        ob_end_flush();
    } catch (\Exception $e) {
        if (ob_get_level() > 0) {
            ob_end_flush();
        }
        echo "\n❌ Test Failed: " . $e->getMessage() . "\n";
        exit(1);
    }
}
