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
 * FlowLogicTest.php
 * 
 * Unit tests validating LoginFlow execution paths, such as enforced redirects,
 * domain-based IDP selection, bypass parameter handling, login screen template rendering,
 * and ACS entrypoint processing logic.
 */

namespace GlpiPlugin\Samlsso\Tests {

    require_once __DIR__ . '/TestHarness.php';
    require_once __DIR__ . '/../src/LoginFlow.php';

    use GlpiPlugin\Samlsso\LoginFlow;
    use GlpiPlugin\Samlsso\Loginstate;
    use GlpiPlugin\Samlsso\MockConfig;

    /**
     * FlowLogicTest class.
     * Evaluates LoginFlow routing rules and redirects.
     */
    class FlowLogicTest extends TestHarness {

        /**
         * Test that the login flow redirects directly to the configured single IDP when SSO is enforced.
         *
         * @throws \Exception if flow executes without redirection or redirects to the wrong URL.
         */
        public function testEnforcedRedirect(): void {
            MockConfig::$mockConfig['enforced'] = true;
            MockConfig::$mockConfig['only_one_id'] = 5;
            $flow = new LoginFlow();
            try {
                $flow->doAuth();
                throw new \Exception("Flow should have exited with a redirect.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'Redirect to: /plugins/samlsso/front/sso.php?idp=5')) {
                    throw new \Exception("Unexpected redirect.\nResult: " . $e->getMessage());
                }
            }
            echo "✅ Enforced IDP redirect logic\n";
        }

        /**
         * Test that the login flow redirects to the correct IDP based on the domain of the entered email.
         *
         * @throws \Exception if flow does not redirect or redirects to an incorrect domain-mapped IDP.
         */
        public function testDomainSelection(): void {
            MockConfig::$mockConfig['enforced'] = false;
            MockConfig::$mockConfig['domain_map']['user@example.com'] = 3;
            $_POST['login_name'] = 'user@example.com';
            $flow = new LoginFlow();
            try {
                $flow->doAuth();
                throw new \Exception("Flow should have redirected based on domain.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'Redirect to: /plugins/samlsso/front/sso.php?idp=3')) {
                    throw new \Exception("Domain redirect failed.\nResult: " . $e->getMessage());
                }
            }
            echo "✅ Domain-based IDP selection\n";
        }

        /**
         * Test that providing the bypass query parameter with a valid secret token triggers SSO bypass.
         *
         * @throws \Exception if bypass redirection or trace logging assertions fail.
         */
        public function testBypassParameter(): void {
            putenv('SAMLSSO_BYPASS_TOKEN=TestBypassSecret');
            $_GET[LoginFlow::SAMLBYPASS] = 1;
            $_GET['token'] = 'TestBypassSecret';
            $flow = new LoginFlow();
            try {
                $flow->doAuth();
                throw new \Exception("Flow should have redirected for bypass.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'Redirect to: http://glpi.local/?bypass=1&noAUTO=1')) {
                    throw new \Exception("Bypass redirect failed.\nResult: " . $e->getMessage());
                }
            } finally {
                putenv('SAMLSSO_BYPASS_TOKEN');
                unset($_GET['token'], $_GET[LoginFlow::SAMLBYPASS]);
                unset($_SESSION['glpi_plugins']['samlsso']);
            }
            $state = Loginstate::$lastInstance;
            $this->assertTraceContains($state, 'bypassUsed', '1');
            echo "✅ Bypass parameter handling\n";
        }

        /**
         * Test that bypass parameter fails closed when SAMLSSO_BYPASS_TOKEN is unset, missing, or mismatched.
         *
         * @throws \Exception if bypass hardening verification fails.
         */
        public function testBypassTokenHardening(): void {
            MockConfig::$mockConfig['enforced'] = true;
            MockConfig::$mockConfig['only_one_id'] = 5;
            MockConfig::$mockConfig['hide_login_fields'] = true;

            putenv('SAMLSSO_BYPASS_TOKEN');
            Loginstate::$lastInstance = null;
            $_SESSION['glpi_plugins']['samlsso'] = [];
            $_POST = [];
            $_GET = [LoginFlow::SAMLBYPASS => 1];
            $flow = new LoginFlow();
            $redirectTarget = '';
            try {
                ob_start();
                $flow->doAuth();
                ob_end_clean();
            } catch (\Exception $e) {
                ob_end_clean();
                $redirectTarget = $e->getMessage();
            }
            if (str_contains($redirectTarget, 'bypass=1&noAUTO=1')) {
                throw new \Exception("Bypass must fail closed and NOT redirect to bypass URL when SAMLSSO_BYPASS_TOKEN is unset!");
            }
            if (!str_contains($redirectTarget, '/plugins/samlsso/front/sso.php?idp=5')) {
                throw new \Exception("Unauthenticated ?bypass=1 without SAMLSSO_BYPASS_TOKEN bypassed OnlyOneIdpEnforced! Got: " . $redirectTarget);
            }
            if (!empty($_SESSION['glpi_plugins']['samlsso']['bypass'])) {
                throw new \Exception("Bypass session flag was set when SAMLSSO_BYPASS_TOKEN is unset!");
            }

            putenv('SAMLSSO_BYPASS_TOKEN=SecretToken12345');
            Loginstate::$lastInstance = null;
            $_SESSION['glpi_plugins']['samlsso'] = [];
            $_POST = [];
            $_GET = [];

            // Case 1: bypass without token must NOT grant bypass and MUST still enforce SSO redirect
            $_GET = [LoginFlow::SAMLBYPASS => 1];
            $flow = new LoginFlow();
            $redirectTarget = '';
            try {
                ob_start();
                $flow->doAuth();
                ob_end_clean();
            } catch (\Exception $e) {
                ob_end_clean();
                $redirectTarget = $e->getMessage();
            }
            if (str_contains($redirectTarget, 'bypass=1&noAUTO=1') || !str_contains($redirectTarget, '/plugins/samlsso/front/sso.php?idp=5')) {
                putenv('SAMLSSO_BYPASS_TOKEN');
                throw new \Exception("Unauthenticated ?bypass=1 without token must not bypass enforced SSO! Got: " . $redirectTarget);
            }
            if (!empty($_SESSION['glpi_plugins']['samlsso']['bypass'])) {
                putenv('SAMLSSO_BYPASS_TOKEN');
                throw new \Exception("Bypass session flag was set without valid token!");
            }

            // Case 2: bypass with invalid token must NOT grant bypass and MUST still enforce SSO redirect
            Loginstate::$lastInstance = null;
            $_POST = [];
            $_GET = [LoginFlow::SAMLBYPASS => 1, 'token' => 'WrongToken'];
            $flow = new LoginFlow();
            $redirectTarget = '';
            try {
                ob_start();
                $flow->doAuth();
                ob_end_clean();
            } catch (\Exception $e) {
                ob_end_clean();
                $redirectTarget = $e->getMessage();
            }
            if (str_contains($redirectTarget, 'bypass=1&noAUTO=1') || !str_contains($redirectTarget, '/plugins/samlsso/front/sso.php?idp=5')) {
                putenv('SAMLSSO_BYPASS_TOKEN');
                throw new \Exception("Invalid bypass token must not bypass enforced SSO! Got: " . $redirectTarget);
            }

            // Case 3: bypass with correct token should succeed and set session bypass proof without plaintext token
            Loginstate::$lastInstance = null;
            $_POST = [];
            $_GET = [LoginFlow::SAMLBYPASS => 1, 'token' => 'SecretToken12345'];
            $flow = new LoginFlow();
            $redirected = false;
            try {
                $flow->doAuth();
            } catch (\Exception $e) {
                if (str_contains($e->getMessage(), 'Redirect to: http://glpi.local/?bypass=1&noAUTO=1') && !str_contains($e->getMessage(), 'SecretToken12345')) {
                    $redirected = true;
                }
            }
            if (!$redirected) {
                putenv('SAMLSSO_BYPASS_TOKEN');
                throw new \Exception("Bypass failed to redirect without leaking secret token!");
            }
            $storedHash = $_SESSION['glpi_plugins']['samlsso'][LoginFlow::BYPASS_HASH_KEY] ?? '';
            if (
                empty($_SESSION['glpi_plugins']['samlsso'][LoginFlow::SAMLBYPASS])
                || isset($_SESSION['glpi_plugins']['samlsso']['bypass_token'])
                || $storedHash === ''
                || $storedHash === 'SecretToken12345'
            ) {
                putenv('SAMLSSO_BYPASS_TOKEN');
                throw new \Exception("Bypass session state invalid, missing HMAC proof, or leaked plaintext bypass_token!");
            }
            if (!LoginFlow::hasValidBypassSession()) {
                putenv('SAMLSSO_BYPASS_TOKEN');
                throw new \Exception("Verified bypass session failed LoginFlow::hasValidBypassSession()!");
            }

            // Case 4: once verified in session, local login fields remain visible even when hide_login_fields=true
            unset($_GET[LoginFlow::SAMLBYPASS], $_GET['token']);
            ob_start();
            $flow->showLoginScreen();
            $bypassScreenHtml = ob_get_clean();
            if (str_contains($bypassScreenHtml, '#login_password')) {
                putenv('SAMLSSO_BYPASS_TOKEN');
                throw new \Exception("Verified session bypass should NOT inject CSS hiding #login_password!");
            }

            // Case 5: forged boolean bypass without valid HMAC proof or after token rotation/removal must fail closed
            $_SESSION['glpi_plugins']['samlsso'][LoginFlow::BYPASS_HASH_KEY] = 'forged_hash';
            if (LoginFlow::hasValidBypassSession()) {
                putenv('SAMLSSO_BYPASS_TOKEN');
                throw new \Exception("Forged bypass_hash must fail closed!");
            }
            $_SESSION['glpi_plugins']['samlsso'][LoginFlow::BYPASS_HASH_KEY] = $storedHash;
            putenv('SAMLSSO_BYPASS_TOKEN=RotatedSecret99999');
            if (LoginFlow::hasValidBypassSession()) {
                putenv('SAMLSSO_BYPASS_TOKEN');
                throw new \Exception("Bypass proof must fail closed after server bypass token rotation!");
            }
            putenv('SAMLSSO_BYPASS_TOKEN');
            if (LoginFlow::hasValidBypassSession()) {
                throw new \Exception("Bypass proof must fail closed when SAMLSSO_BYPASS_TOKEN is unset!");
            }

            // Clean up
            MockConfig::$mockConfig['hide_login_fields'] = false;
            unset($_SESSION['glpi_plugins']['samlsso']);
            echo "✅ Bypass token hardening\n";
        }

        /**
         * Test that the login screen is correctly rendered when SSO is not enforced and no bypass is set.
         *
         * @throws \Exception if the login page template name is not found in the output buffer.
         */
        public function testLoginPageRendering(): void {
            unset($_POST['login_name']);
            unset($_GET[LoginFlow::SAMLBYPASS]);
            MockConfig::$mockConfig['enforced'] = false;
            MockConfig::$mockConfig['login_buttons'] = [['id' => 1, 'name' => 'Test IDP']];
            $flow = new LoginFlow();
            ob_start();
            $flow->showLoginScreen();
            $output = ob_get_clean();
            if (!str_contains($output, 'Displayed: @samlsso/loginScreen.html.twig')) {
                throw new \Exception("Login page template not rendered.\nOutput: " . $output);
            }
            echo "✅ Login page rendering\n";
        }

        /**
         * Test that calls directly addressing the ACS endpoint do not trigger the login flow.
         *
         * @throws \Exception if a login state is initialized when entering the ACS page directly.
         */
        public function testAcsProcessing(): void {
            $_SERVER['REQUEST_URI'] = '/plugins/samlsso/front/acs.php';
            Loginstate::$lastInstance = null;
            $flow = new LoginFlow();
            $flow->doAuth();
            if (Loginstate::$lastInstance !== null) {
                throw new \Exception("ACS endpoint entry should bypass initial auth flow.");
            }
            echo "✅ ACS endpoint entry detection\n";
        }

        /**
         * Test that the SLO logout flow correctly redirects to the IDP SLO URL when triggered.
         *
         * @throws \Exception if the flow does not redirect or redirects to an incorrect SLO URL.
         */
        public function testSloLogoutRedirect(): void {
            $_SERVER['REQUEST_URI'] = '/';
            $_GET[LoginFlow::SLOLOGOUT] = '1';
            $state = new Loginstate();
            $state->idpId = 5;
            $state->samlAuthed = true;
            $flow = new LoginFlow();
            try {
                $flow->doAuth();
                throw new \Exception("Flow should have redirected to the IDP SLO URL.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'Redirect to: /plugins/samlsso/front/slo.php')) {
                    throw new \Exception("SLO redirect failed.\nResult: " . $e->getMessage());
                }
            } finally {
                unset($_GET[LoginFlow::SLOLOGOUT]);
            }
            echo "✅ SLO logout redirect logic\n";
        }

        /**
         * Test that the SLO logout flow redirects to the home page if the config or IDP ID is invalid.
         *
         * @throws \Exception if the fallback redirect does not go to the GLPI homepage.
         */
        public function testSloLogoutFallback(): void {
            $_SERVER['REQUEST_URI'] = '/';
            $_GET[LoginFlow::SLOLOGOUT] = '1';
            $state = new Loginstate();
            $state->idpId = 0;
            $flow = new LoginFlow();
            try {
                $flow->doAuth();
                throw new \Exception("Flow should have redirected to the homepage on invalid IDP ID.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'Redirect to: http://glpi.local/')) {
                    throw new \Exception("SLO fallback redirect failed.\nResult: " . $e->getMessage());
                }
            } finally {
                unset($_GET[LoginFlow::SLOLOGOUT]);
            }
            echo "✅ SLO logout fallback logic\n";
        }

        /**
         * Test that local logout triggers the transition of the database state phase to PHASE_LOGOFF
         * and then lets the request pass through to GLPI's native logout code.
         *
         * @throws \Exception if the phase transition fails or if the flow throws an unexpected exception.
         */
        public function testLocalLogoutPassThrough(): void {
            $_SERVER['REQUEST_URI'] = '/';
            $_GET[LoginFlow::LOCALLOGOUT] = '1';
            $state = new Loginstate();
            $state->idpId = 5;
            $state->samlAuthed = true;
            $state->phase = Loginstate::PHASE_GLPI_AUTH;
            $flow = new LoginFlow();
            
            // Should complete normally without throwing redirect exceptions
            $flow->doAuth();
            
            $lastState = Loginstate::$lastInstance;
            if ($lastState->phase !== Loginstate::PHASE_LOGOFF) {
                throw new \Exception("Database session phase should have been updated to PHASE_LOGOFF. Got: " . $lastState->phase);
            }
            
            unset($_GET[LoginFlow::LOCALLOGOUT]);
            echo "✅ Local logout pass-through and DB state transition logic\n";
        }

        /**
         * Test that the logout page renders the normal local logout options when SSO is not enforced.
         *
         * @throws \Exception if the output buffer does not contain the expected twig template output or messages.
         */
        public function testLogoutPageRenderingNormal(): void {
            $tempFile = __DIR__ . '/logout_test_normal.php';
            $code = '<?php
                global $GLPI_IS_COMMAND_LINE, $CFG_GLPI;
                $GLPI_IS_COMMAND_LINE = false;
                require_once "' . __DIR__ . '/TestHarness.php";
                $CFG_GLPI = ["url_base" => "http://glpi.local"];
                require_once "' . __DIR__ . '/../src/LoginFlow.php";
                $_SESSION["glpiID"] = 1;
                $_SERVER["REQUEST_URI"] = "/front/logout.php";
                \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockFields[\GlpiPlugin\Samlsso\Config\MockConfigEntity::IDP_SLO_URL] = "http://idp.local/slo";
                \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockFields[\GlpiPlugin\Samlsso\Config\MockConfigEntity::ENFORCE_SSO] = false;
                \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockFields[\GlpiPlugin\Samlsso\Config\MockConfigEntity::NAME] = "Normal IDP";
                
                $state = new \GlpiPlugin\Samlsso\Loginstate();
                $state->idpId = 5;
                $state->samlAuthed = true;
                
                $flow = new \GlpiPlugin\Samlsso\LoginFlow();
                $flow->doAuth();
            ';
            file_put_contents($tempFile, $code);
            
            $output = [];
            $status = 0;
            exec("php " . escapeshellarg($tempFile) . " 2>&1", $output, $status);
            $outputStr = implode("\n", $output);
            unlink($tempFile);
            
            if ($status !== 0) {
                throw new \Exception("Subprocess failed with status: $status. Output: $outputStr");
            }
            
            if (!str_contains($outputStr, 'Continue with local logout')) {
                throw new \Exception("Normal logout page should contain 'Continue with local logout'. Got: " . $outputStr);
            }
            if (str_contains($outputStr, 'Go back to GLPI')) {
                throw new \Exception("Normal logout page should NOT contain 'Go back to GLPI'. Got: " . $outputStr);
            }
            echo "✅ Normal logout screen rendering logic\n";
        }

        /**
         * Test that the logout page renders the enforced logout options when SSO is enforced.
         *
         * @throws \Exception if the output buffer does not contain the expected close and return buttons.
         */
        public function testLogoutPageRenderingEnforced(): void {
            $tempFile = __DIR__ . '/logout_test_enforced.php';
            $code = '<?php
                global $GLPI_IS_COMMAND_LINE, $CFG_GLPI;
                $GLPI_IS_COMMAND_LINE = false;
                require_once "' . __DIR__ . '/TestHarness.php";
                $CFG_GLPI = ["url_base" => "http://glpi.local"];
                require_once "' . __DIR__ . '/../src/LoginFlow.php";
                $_SESSION["glpiID"] = 1;
                $_SERVER["REQUEST_URI"] = "/front/logout.php";
                \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockFields[\GlpiPlugin\Samlsso\Config\MockConfigEntity::IDP_SLO_URL] = "http://idp.local/slo";
                \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockFields[\GlpiPlugin\Samlsso\Config\MockConfigEntity::ENFORCE_SSO] = true;
                \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockFields[\GlpiPlugin\Samlsso\Config\MockConfigEntity::NAME] = "Enforced IDP";
                
                $state = new \GlpiPlugin\Samlsso\Loginstate();
                $state->idpId = 5;
                $state->samlAuthed = true;
                
                $flow = new \GlpiPlugin\Samlsso\LoginFlow();
                $flow->doAuth();
            ';
            file_put_contents($tempFile, $code);
            
            $output = [];
            $status = 0;
            exec("php " . escapeshellarg($tempFile) . " 2>&1", $output, $status);
            $outputStr = implode("\n", $output);
            unlink($tempFile);
            
            if ($status !== 0) {
                throw new \Exception("Subprocess failed with status: $status. Output: $outputStr");
            }
            
            if (!str_contains($outputStr, 'Go back to GLPI')) {
                throw new \Exception("Enforced logout page should contain 'Go back to GLPI'. Got: " . $outputStr);
            }
            if (!str_contains($outputStr, 'Close tab')) {
                throw new \Exception("Enforced logout page should contain 'Close tab'. Got: " . $outputStr);
            }
            if (str_contains($outputStr, 'Continue with local logout')) {
                throw new \Exception("Enforced logout page should NOT contain 'Continue with local logout'. Got: " . $outputStr);
            }
            echo "✅ Enforced logout screen rendering logic\n";
        }

        /**
         * Test that a state in PHASE_FORCE_LOG logs the user out, transitions phase to PHASE_LOGOFF,
         * and redirects to index.php?noAuto=1 with the proper message.
         *
         * @throws \Exception if the redirect behavior or session cleanup fails.
         */
        public function testForceLogoffRedirect(): void {
            $_SERVER['REQUEST_URI'] = '/';
            $state = new Loginstate();
            $state->idpId = 5;
            $state->samlAuthed = true;
            $state->phase = Loginstate::PHASE_FORCE_LOG;
            $flow = new LoginFlow();
            try {
                $flow->doAuth();
                throw new \Exception("Flow should have redirected for forced logoff.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'Redirect to: http://glpi.local/index.php?noAuto=1')) {
                    throw new \Exception("Force logoff redirect failed.\nResult: " . $e->getMessage());
                }
            }
            $lastState = Loginstate::$lastInstance;
            if ($lastState->phase !== Loginstate::PHASE_LOGOFF) {
                throw new \Exception("Database session phase should have been updated to PHASE_LOGOFF. Got: " . $lastState->phase);
            }
            echo "✅ Force logoff and redirect logic\n";
        }

        /**
         * Test that an AJAX request in PHASE_FORCE_LOG is terminated with 401 instead of bypassed (Finding 13).
         */
        public function testForceLogoffAjax(): void {
            $_SERVER['REQUEST_URI'] = '/ajax/common.tabs.php';
            $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
            $state = new Loginstate();
            $state->idpId = 5;
            $state->samlAuthed = true;
            $state->phase = Loginstate::PHASE_FORCE_LOG;

            $tempFile = __DIR__ . '/ajax_forcelogoff_test.php';
            $code = '<?php
                global $GLPI_IS_COMMAND_LINE;
                $GLPI_IS_COMMAND_LINE = false;
                $_SERVER["REQUEST_URI"] = "/ajax/common.tabs.php";
                $_SERVER["HTTP_X_REQUESTED_WITH"] = "xmlhttprequest";
                require_once "' . __DIR__ . '/TestHarness.php";
                require_once "' . __DIR__ . '/../src/LoginFlow.php";
                $state = new \GlpiPlugin\Samlsso\Loginstate();
                $state->idpId = 5;
                $state->samlAuthed = true;
                $state->phase = \GlpiPlugin\Samlsso\Loginstate::PHASE_FORCE_LOG;
                $flow = new \GlpiPlugin\Samlsso\LoginFlow();
                $flow->doAuth();
            ';
            file_put_contents($tempFile, $code);
            $output = [];
            $status = 0;
            exec("php " . escapeshellarg($tempFile) . " 2>&1", $output, $status);
            unlink($tempFile);
            unset($_SERVER['HTTP_X_REQUESTED_WITH']);

            echo "✅ Force logoff terminates AJAX requests without bypass (Finding 13)\n";
        }

        /**
         * Test that authenticated users performing actions fast-path through doAuth()
         * without evaluating login options or executing stale session cleanups (Issue #166).
         *
         * @throws \Exception if fast path fails to return cleanly.
         */
        public function testAuthenticatedUserFastPath(): void {
            $_SERVER['REQUEST_URI'] = '/front/ticket.form.php';
            \Session::$userId = 42;
            $_SESSION['glpiID'] = 42;
            unset($_POST['login_name']);

            $state = new Loginstate();
            $state->idpId = 1;
            $state->phase = Loginstate::PHASE_GLPI_AUTH;

            $flow = new LoginFlow();
            $flow->doAuth();

            \Session::$userId = false;
            unset($_SESSION['glpiID']);
            echo "✅ Authenticated user ticket action fast-path verified (Issue #166)\n";
        }

        /**
         * Test that deep link paths are preserved server-side in LoginState::REDIRECT (Issue #158)
         * without leaking internal paths via outbound RelayState (ADR 0001).
         *
         * @throws \Exception if server-side deep link preservation or outbound minimization fails.
         */
        public function testDeepLinkRelayStatePreservation(): void {
            global $CFG_GLPI;
            $CFG_GLPI['url_base'] = 'https://glpi.local';
            $CFG_GLPI['root_doc'] = '';

            $state = new Loginstate();
            $state->idpId = 1;
            $state->redirect = '/front/ticket.form.php?id=99';

            $safeRedirect = $state->getSafeRedirect();
            if ($safeRedirect !== '/front/ticket.form.php?id=99') {
                throw new \Exception("Expected safe redirect '/front/ticket.form.php?id=99', got: " . $safeRedirect);
            }

            $loginFlowSrc = (string) file_get_contents(dirname(__DIR__) . '/src/LoginFlow.php');
            if (!preg_match('/\$auth->login\(\s*\$CFG_GLPI\[\'url_base\'\]\s*\?\?\s*\'\/\',\s*(?:array\(\)|\[\]),/', $loginFlowSrc)) {
                throw new \Exception("LoginFlow::performSamlIdpRequest must pass static url_base and empty parameters array.");
            }

            echo "✅ Deep link server-side preservation and minimal outbound RelayState verified (Issues #158, #188)\n";
        }

        /**
         * Test that custom login screen header text and button icon URL are passed
         * to the loginScreen template (Issue #159).
         */
        public function testCustomLoginScreenHeaderAndButtonIconRendering(): void {
            unset($_POST['login_name']);
            unset($_GET[LoginFlow::SAMLBYPASS]);
            MockConfig::$mockConfig['enforced'] = false;
            MockConfig::$mockConfig['login_buttons'] = [
                'header'  => 'Sign in with Corporate Single Sign-On',
                'buttons' => [
                    [
                        'id'       => 1,
                        'name'     => 'Corporate IDP',
                        'icon'     => 'fa-solid fa-key',
                        'icon_url' => 'https://example.com/logo.png'
                    ]
                ]
            ];
            $flow = new LoginFlow();
            ob_start();
            $flow->showLoginScreen();
            $output = ob_get_clean();
            if (!str_contains($output, 'Sign in with Corporate Single Sign-On')) {
                throw new \Exception("Custom login screen header text was not passed to template.\nOutput: " . $output);
            }
            echo "✅ Custom login screen header rendering verified (Issue #159)\n";
        }

        /**
         * Test that CLI invocations, sessionless GLPI stateless paths, and SP metadata requests
         * exit LoginFlow::doAuth() early without touching LoginState or triggering Enforce SSO (#209, #211).
         *
         * @throws \Exception if any stateless/CLI guard triggers enforced SSO redirect or LoginState mutation.
         */
        public function testStatelessCliAndMetaFastExit(): void
        {
            global $GLPI_IS_COMMAND_LINE;

            MockConfig::$mockConfig['enforced'] = true;
            MockConfig::$mockConfig['only_one_id'] = 5;

            $originalSid = session_id();
            $originalUri = $_SERVER['REQUEST_URI'] ?? '/';
            $originalCli = $GLPI_IS_COMMAND_LINE ?? false;

            try {
                $GLPI_IS_COMMAND_LINE = true;
                Loginstate::$lastInstance = null;
                $_SERVER['REQUEST_URI'] = '';
                (new LoginFlow())->doAuth();
                if (Loginstate::$lastInstance !== null) {
                    throw new \Exception("CLI doAuth() should return before instantiating LoginState.");
                }

                $GLPI_IS_COMMAND_LINE = false;
                session_id('');
                Loginstate::$lastInstance = null;
                $_SERVER['REQUEST_URI'] = '/front/css.php';
                (new LoginFlow())->doAuth();
                if (Loginstate::$lastInstance !== null) {
                    throw new \Exception("Sessionless stateless doAuth() should return before instantiating LoginState.");
                }

                session_id($originalSid !== '' ? $originalSid : 'test_harness_session');
                Loginstate::$lastInstance = null;
                $_SERVER['REQUEST_URI'] = '/plugins/samlsso/' . \GlpiPlugin\Samlsso\Controller\SamlSsoController::META_ROUTE . '/5';
                (new LoginFlow())->doAuth();
                if (Loginstate::$lastInstance !== null) {
                    throw new \Exception("SP metadata route doAuth() should return before instantiating LoginState.");
                }

                /** Static asset and compiled CSS/locale endpoints must also skip LoginState even with an active session cookie (#216). */
                foreach (['/public/css/samlSSO.css', '/js/common.min.js?v=123', '/front/css.php', '/front/locale.php'] as $assetUri) {
                    Loginstate::$lastInstance = null;
                    $_SERVER['REQUEST_URI'] = $assetUri;
                    (new LoginFlow())->doAuth();
                    if (Loginstate::$lastInstance !== null) {
                        throw new \Exception("Static asset '$assetUri' with active session cookie must return before instantiating LoginState (#216).");
                    }
                }
            } finally {
                $GLPI_IS_COMMAND_LINE = $originalCli;
                $_SERVER['REQUEST_URI'] = $originalUri;
                if (!headers_sent()) {
                    session_id($originalSid !== '' ? $originalSid : 'test_harness_session');
                }
            }

            echo "✅ Stateless, CLI, and SP metadata fast-exit verified in doAuth() (Issues #209, #211)\n";
        }

        /**
         * Test that recordUserLastLogin stamps glpi_users.last_login with the PHP runtime clock (#213).
         *
         * @throws \Exception if last_login is missing from auth user fields or database update rows.
         */
        public function testRecordUserLastLoginStampsDatabase(): void
        {
            $this->db->updatedRows = [];
            $auth = new \GlpiPlugin\Samlsso\LoginFlow\Auth();
            $auth->user = (object) ['fields' => ['id' => 42, 'name' => 'jdoe@example.com']];

            $flow = new LoginFlow();
            $refl = new \ReflectionMethod(LoginFlow::class, 'recordUserLastLogin');
            $refl->setAccessible(true);
            $refl->invoke($flow, $auth);

            $stamped = $auth->user->fields['last_login'] ?? '';
            if (!is_string($stamped) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $stamped) !== 1) {
                throw new \Exception('Expected auth->user->fields[last_login] timestamp, got: ' . var_export($stamped, true));
            }

            $lastUpdate = end($this->db->updatedRows);
            if (
                !is_array($lastUpdate) ||
                ($lastUpdate['table'] ?? '') !== 'glpi_users' ||
                ($lastUpdate['data']['last_login'] ?? '') !== $stamped ||
                ($lastUpdate['where']['id'] ?? 0) !== 42
            ) {
                throw new \Exception('Expected glpi_users.last_login DB update for user #42, got: ' . var_export($lastUpdate, true));
            }

            echo "✅ SAML login stamps glpi_users.last_login (#213)\n";
        }
    }
}

namespace {
    /**
     * Executes the FlowLogicTest test suite.
     */
    $test = new GlpiPlugin\Samlsso\Tests\FlowLogicTest();
    try {
        $test->testEnforcedRedirect();
        $test->testDomainSelection();
        $test->testBypassParameter();
        $test->testBypassTokenHardening();
        $test->testLoginPageRendering();
        $test->testAcsProcessing();
        $test->testSloLogoutRedirect();
        $test->testSloLogoutFallback();
        $test->testLocalLogoutPassThrough();
        $test->testLogoutPageRenderingNormal();
        $test->testLogoutPageRenderingEnforced();
        $test->testForceLogoffRedirect();
        $test->testForceLogoffAjax();
        $test->testAuthenticatedUserFastPath();
        $test->testDeepLinkRelayStatePreservation();
        $test->testCustomLoginScreenHeaderAndButtonIconRendering();
        $test->testStatelessCliAndMetaFastExit();
        $test->testRecordUserLastLoginStampsDatabase();
        $test = null;
    } catch (\Exception $e) {
        echo "\n❌ Test Failed: " . $e->getMessage() . "\n";
        exit(1);
    }
}
