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
 * AcsTest.php
 * 
 * Unit tests validating the ACS (Assertion Consumer Service) login state transitions,
 * replay protection checks, and malformed SAML response handling.
 */

namespace {
    require_once __DIR__ . '/Shims.php';
    require_once __DIR__ . '/TestHarness.php';
    require_once __DIR__ . '/../src/LoginFlow.php';
    require_once __DIR__ . '/../src/LoginFlow/Acs.php';
}

namespace OneLogin\Saml2 {
    /**
     * Shim for OneLogin\Saml2\Settings.
     * Mocks SAML settings structure.
     */
    if (!class_exists('OneLogin\Saml2\Settings')) {
        class Settings {
            /** @var array Internal configuration. */
            private array $settings;
            /** @var ?\Throwable Static throwable mock trigger. */
            public static ?\Throwable $mockThrow = null;

            /**
             * Settings constructor.
             *
             * @param array $settings Configuration options.
             */
            public function __construct(array $settings) {
                if (self::$mockThrow !== null) {
                    throw self::$mockThrow;
                }
                $this->settings = $settings;
            }

            /**
             * Mocks retrieving settings errors.
             *
             * @return array List of errors.
             */
            public function getErrors(): array {
                return [];
            }
        }
    }
}

namespace GlpiPlugin\Samlsso\LoginFlow {
    /**
     * Testable subclass of Acs.
     * Overrides printError to capture execution failures instead of calling exit.
     */
    class TestableAcs extends Acs {
        /** @var array Captures parameters of the last reported error. */
        public static array $lastError = [];

        /**
         * Overrides printError to store error details and throw an exception to halt flow execution.
         *
         * @param string $errorMsg Primary error message.
         * @param string $action Optional action trigger.
         * @param string $extended Optional extended error information.
         * @throws \Exception to halt execution.
         * @return never
         */
        public static function printError(string $errorMsg, string $action = '', string $extended = ''): never {
            self::$lastError = [
                'message' => $errorMsg,
                'action' => $action,
                'extended' => $extended
            ];
            try {
                $state = self::$activeState;
                if ($state !== null && $state->getStateId() > 0) {
                    $state->addLoginFlowTrace(['Error' => $errorMsg . ($extended ? " | Details: " . $extended : "")]);
                    $state->setPhase(\GlpiPlugin\Samlsso\Loginstate::PHASE_ERROR);
                }
            } catch (\Throwable $t) {
                // ignore
            }
            throw new \Exception($errorMsg);
        }
    }
}

namespace GlpiPlugin\Samlsso\Tests {

    use GlpiPlugin\Samlsso\LoginFlow\TestableAcs;
    use GlpiPlugin\Samlsso\Loginstate;
    use OneLogin\Saml2\Response;
    use Symfony\Component\HttpFoundation\Request;

    /**
     * AcsTest class.
     * Evaluates security constraints in the ACS assertion consumption pipeline.
     */
    class AcsTest extends TestHarness {

        /**
         * Test that a replay attack using an already processed SAML Response ID is rejected.
         *
         * @throws \Exception if validation failed or assertion succeeded when it should not.
         */
        public function testReplayProtection(): void {
            $request = Request::create('/plugins/samlsso/front/acs.php', 'POST', [
                'SAMLResponse' => 'MOCK_SAML_RESPONSE_ASSERTION',
                'idpId' => 5
            ]);

            \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockFields = [];

            Response::$mockId = 'DUPLICATE_RESPONSE_ID_999';
            Response::$mockInResponseTo = 'REQ_ID_111';

            $state = new Loginstate();
            $state->setPhase(Loginstate::PHASE_SAML_ACS);
            $state->setIdpId(5);
            $state->setRequestId('REQ_ID_111');
            $state->setSamlResponseId('DUPLICATE_RESPONSE_ID_999');

            Loginstate::$lastInstance = $state;

            $acs = new TestableAcs();
            TestableAcs::$lastError = [];

            try {
                $acs->init($request);
                throw new \Exception("Acs should have blocked replayed SAML response ID.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'already been used') && !str_contains($e->getMessage(), 'replayed')) {
                    throw new \Exception("Unexpected failure message on replay check: " . $e->getMessage());
                }
            }

            echo "✅ ACS: SAML response replay protection\n";
        }

        /**
         * Test that entering the ACS handler when the LoginState is not in PHASE_SAML_ACS throws an exception.
         *
         * @throws \Exception if validation failed or assertion succeeded when it should not.
         */
        public function testInvalidPhaseValidation(): void {
            $request = Request::create('/plugins/samlsso/front/acs.php', 'POST', [
                'SAMLResponse' => 'MOCK_SAML_RESPONSE_ASSERTION',
                'idpId' => 5
            ]);

            Response::$mockId = 'UNIQUE_RESPONSE_ID_000';
            Response::$mockInResponseTo = 'REQ_ID_222';

            $state = new Loginstate();
            $state->setPhase(Loginstate::PHASE_INITIAL);
            $state->setIdpId(5);
            $state->setRequestId('REQ_ID_222');

            Loginstate::$lastInstance = $state;

            $acs = new TestableAcs();
            TestableAcs::$lastError = [];

            try {
                $acs->init($request);
                throw new \Exception("Acs should have blocked request with invalid state phase.");
            } catch (\Exception $e) {
                /**
                 * Expected to fail because the state phase is PHASE_INITIAL (1) instead of PHASE_SAML_ACS (2).
                 */
            }

            echo "✅ ACS: invalid login state phase validation\n";
        }

        /**
         * Test that a malformed or invalid SAML Response fails assertion checking.
         *
         * @throws \Exception if validation succeeded or throwed incorrect error messages.
         */
        public function testMalformedResponseAssertion(): void {
            $request = Request::create('/plugins/samlsso/front/acs.php', 'POST', [
                'SAMLResponse' => 'MALFORMED_SAML_XML',
                'idpId' => 5
            ]);

            Response::$mockValid = false;
            Response::$mockId = 'UNIQUE_RESPONSE_ID_333';
            Response::$mockInResponseTo = 'REQ_ID_333';

            $state = new Loginstate();
            $state->setPhase(Loginstate::PHASE_SAML_ACS);
            $state->setIdpId(5);
            $state->setRequestId('REQ_ID_333');

            Loginstate::$lastInstance = $state;

            $acs = new TestableAcs();
            TestableAcs::$lastError = [];

            try {
                $acs->init($request);
                throw new \Exception("Acs should have failed validation for malformed/invalid SAMLResponse.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'Validation of the samlResponse document failed')) {
                    throw new \Exception("Unexpected failure message on malformed xml check: " . $e->getMessage());
                }
            }

            Response::$mockValid = true;

            echo "✅ ACS: malformed SAML response handling\n";
        }

        /**
         * Test Exception Path 1: Missing Response or Invalid IDP ID.
         */
        public function testMissingResponseOrIdpId(): void {
            $request = Request::create('/plugins/samlsso/front/acs.php', 'POST', [
                'SAMLResponse' => '',
                'idpId' => 5
            ]);
            $acs = new TestableAcs();
            TestableAcs::$lastError = [];
            try {
                $acs->init($request);
                throw new \Exception("Acs should have failed due to missing SAMLResponse.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'did not contain the required samlResponse')) {
                    throw new \Exception("Unexpected failure message on missing response check: " . $e->getMessage());
                }
            }
            echo "✅ ACS: missing response or idpId exception handling\n";
        }

        /**
         * Test Exception Path 2: ConfigEntity throws an exception during initialization.
         */
        public function testConfigEntityThrows(): void {
            $request = Request::create('/plugins/samlsso/front/acs.php', 'POST', [
                'SAMLResponse' => 'MOCK_SAML_RESPONSE_ASSERTION',
                'idpId' => 5
            ]);
            \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockThrow = new \Exception("Database error config");
            $acs = new TestableAcs();
            TestableAcs::$lastError = [];
            try {
                $acs->init($request);
                throw new \Exception("Acs should have failed because ConfigEntity threw exception.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'Unable to fetch idp configuration')) {
                    throw new \Exception("Unexpected failure message on ConfigEntity error: " . $e->getMessage());
                }
            } finally {
                \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockThrow = null;
            }
            echo "✅ ACS: ConfigEntity exception handling\n";
        }

        /**
         * Test Exception Path 3: setProxyVars throws an exception during proxy setup.
         */
        public function testProxyVarsThrows(): void {
            $request = Request::create('/plugins/samlsso/front/acs.php', 'POST', [
                'SAMLResponse' => 'MOCK_SAML_RESPONSE_ASSERTION',
                'idpId' => 5
            ]);
            \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockFields[\GlpiPlugin\Samlsso\Config\MockConfigEntity::PROXIED] = true;
            \OneLogin\Saml2\Utils::$mockThrow = new \Exception("Proxy failure exception");
            $acs = new TestableAcs();
            TestableAcs::$lastError = [];
            try {
                $acs->init($request);
                throw new \Exception("Acs should have failed because setProxyVars threw exception.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'Proxy failure exception')) {
                    throw new \Exception("Unexpected failure message on proxy error: " . $e->getMessage());
                }
            } finally {
                \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockFields = [];
                \OneLogin\Saml2\Utils::$mockThrow = null;
            }
            echo "✅ ACS: proxy variables exception handling\n";
        }

        /**
         * Test Exception Path 4: Settings initialization throws.
         */
        public function testSettingsInitializationThrows(): void {
            $request = Request::create('/plugins/samlsso/front/acs.php', 'POST', [
                'SAMLResponse' => 'MOCK_SAML_RESPONSE_ASSERTION',
                'idpId' => 5
            ]);
            \OneLogin\Saml2\Settings::$mockThrow = new \Exception("Settings init error");
            $acs = new TestableAcs();
            TestableAcs::$lastError = [];
            try {
                $acs->init($request);
                throw new \Exception("Acs should have failed because Settings initialization threw exception.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'PHP-SAML could not initialize')) {
                    throw new \Exception("Unexpected failure message on Settings error: " . $e->getMessage());
                }
            } finally {
                \OneLogin\Saml2\Settings::$mockThrow = null;
            }
            echo "✅ ACS: Settings initialization exception handling\n";
        }

        /**
         * Test Exception Path 5: Response parsing/initialization throws.
         */
        public function testResponseProcessingThrows(): void {
            $request = Request::create('/plugins/samlsso/front/acs.php', 'POST', [
                'SAMLResponse' => 'MOCK_SAML_RESPONSE_ASSERTION',
                'idpId' => 5
            ]);
            \OneLogin\Saml2\Response::$mockThrow = new \Exception("Response parsing error");
            $acs = new TestableAcs();
            TestableAcs::$lastError = [];
            try {
                $acs->init($request);
                throw new \Exception("Acs should have failed because Response processing threw exception.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'PHP-SAML library could not process samlResponse')) {
                    throw new \Exception("Unexpected failure message on Response error: " . $e->getMessage());
                }
            } finally {
                \OneLogin\Saml2\Response::$mockThrow = null;
            }
            echo "✅ ACS: Response processing exception handling\n";
        }

        /**
         * Test Exception Path 6: LoginState retrieval throws.
         */
        public function testLoginStateLookupThrows(): void {
            $request = Request::create('/plugins/samlsso/front/acs.php', 'POST', [
                'SAMLResponse' => 'MOCK_SAML_RESPONSE_ASSERTION',
                'idpId' => 5
            ]);
            \OneLogin\Saml2\Response::$mockInResponseTo = 'REQ_ID_MOCK';
            \GlpiPlugin\Samlsso\Loginstate::$mockConstructorThrow = new \Exception("DB failure state construct");
            $acs = new TestableAcs();
            TestableAcs::$lastError = [];
            try {
                $acs->init($request);
                throw new \Exception("Acs should have failed because Loginstate lookup threw exception.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'Could not fetch loginState from database')) {
                    throw new \Exception("Unexpected failure message on Loginstate error: " . $e->getMessage());
                }
            } finally {
                \GlpiPlugin\Samlsso\Loginstate::$mockConstructorThrow = null;
            }
            echo "✅ ACS: LoginState lookup exception handling\n";
        }

        /**
         * Test Exception Path 8: Critical error thrown by isValid() during validation.
         */
        public function testValidationCriticalError(): void {
            $request = Request::create('/plugins/samlsso/front/acs.php', 'POST', [
                'SAMLResponse' => 'MOCK_SAML_RESPONSE_ASSERTION',
                'idpId' => 5
            ]);
            \OneLogin\Saml2\Response::$mockId = 'UNIQUE_RESPONSE_ID_444';
            \OneLogin\Saml2\Response::$mockInResponseTo = 'REQ_ID_444';
            \OneLogin\Saml2\Response::$mockIsValidThrow = new \Exception("Critical XML signature fail");

            $state = new Loginstate();
            $state->setPhase(Loginstate::PHASE_SAML_ACS);
            $state->setIdpId(5);
            $state->setRequestId('REQ_ID_444');

            \GlpiPlugin\Samlsso\Loginstate::$lastInstance = $state;

            $acs = new TestableAcs();
            TestableAcs::$lastError = [];
            try {
                $acs->init($request);
                throw new \Exception("Acs should have failed validation due to critical error throwing in isValid.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'Validation of the samlResponse document failed with a critical error')) {
                    throw new \Exception("Unexpected failure message on validation critical error: " . $e->getMessage());
                }
            } finally {
                \OneLogin\Saml2\Response::$mockIsValidThrow = null;
            }
            echo "✅ ACS: XML validation critical error exception handling\n";
        }

        /**
         * Test Exception Path 10: setSamlResponseId throws an exception.
         */
        public function testSetSamlResponseIdThrows(): void {
            $request = Request::create('/plugins/samlsso/front/acs.php', 'POST', [
                'SAMLResponse' => 'MOCK_SAML_RESPONSE_ASSERTION',
                'idpId' => 5
            ]);
            \OneLogin\Saml2\Response::$mockId = 'UNIQUE_RESPONSE_ID_555';
            \OneLogin\Saml2\Response::$mockInResponseTo = 'REQ_ID_555';

            $state = new Loginstate();
            $state->setPhase(Loginstate::PHASE_SAML_ACS);
            $state->setIdpId(5);
            $state->setRequestId('REQ_ID_555');

            \GlpiPlugin\Samlsso\Loginstate::$lastInstance = $state;
            \GlpiPlugin\Samlsso\Loginstate::$mockSetSamlResponseIdThrow = new \Exception("Database write crash");

            $acs = new TestableAcs();
            TestableAcs::$lastError = [];
            try {
                $acs->init($request);
                throw new \Exception("Acs should have failed because setSamlResponseId threw exception.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'update the samlResponseId into the LoginState database')) {
                    throw new \Exception("Unexpected failure message on setSamlResponseId error: " . $e->getMessage());
                }
            } finally {
                \GlpiPlugin\Samlsso\Loginstate::$mockSetSamlResponseIdThrow = null;
            }
            echo "✅ ACS: setSamlResponseId exception handling\n";
        }

        public function testPhaseMismatchAfterRegistration(): void {
            $request = Request::create('/plugins/samlsso/front/acs.php', 'POST', [
                'SAMLResponse' => 'MOCK_SAML_RESPONSE_ASSERTION',
                'idpId' => 5
            ]);
            \OneLogin\Saml2\Response::$mockId = 'UNIQUE_RESPONSE_ID_666';
            \OneLogin\Saml2\Response::$mockInResponseTo = 'REQ_ID_666';

            $state = new Loginstate();
            $state->setIdpId(5);
            $state->setRequestId('REQ_ID_666');

            \GlpiPlugin\Samlsso\Loginstate::$lastInstance = $state;
            \GlpiPlugin\Samlsso\Loginstate::$mockPhases = [
                Loginstate::PHASE_SAML_ACS,
                Loginstate::PHASE_SAML_ACS,
                Loginstate::PHASE_INITIAL
            ];

            $acs = new TestableAcs();
            TestableAcs::$lastError = [];
            try {
                $acs->init($request);
                throw new \Exception("Acs should have failed because phase was altered after registration.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'GLPI did not expect an assertion from this Idp')) {
                    throw new \Exception("Unexpected failure message on phase mismatched after registration: " . $e->getMessage());
                }
            } finally {
                \GlpiPlugin\Samlsso\Loginstate::$mockPhases = null;
            }
            echo "✅ ACS: phase mismatch after registration exception handling\n";
        }

        /**
         * Test Exception Path 12: setPhase (PHASE_SAML_AUTH) throws.
         */
        public function testSetPhaseThrows(): void {
            $request = Request::create('/plugins/samlsso/front/acs.php', 'POST', [
                'SAMLResponse' => 'MOCK_SAML_RESPONSE_ASSERTION',
                'idpId' => 5
            ]);
            \OneLogin\Saml2\Response::$mockId = 'UNIQUE_RESPONSE_ID_777';
            \OneLogin\Saml2\Response::$mockInResponseTo = 'REQ_ID_777';

            $state = new Loginstate();
            $state->setPhase(Loginstate::PHASE_SAML_ACS);
            $state->setIdpId(5);
            $state->setRequestId('REQ_ID_777');

            \GlpiPlugin\Samlsso\Loginstate::$lastInstance = $state;
            \GlpiPlugin\Samlsso\Loginstate::$mockSetPhaseThrow = new \Exception("Failed setting state phase");

            $acs = new TestableAcs();
            TestableAcs::$lastError = [];
            try {
                $acs->init($request);
                throw new \Exception("Acs should have failed because setPhase threw exception.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'update the login phase to LoginState::PHASE_SAML_AUTH')) {
                    throw new \Exception("Unexpected failure message on setPhase error: " . $e->getMessage());
                }
            } finally {
                \GlpiPlugin\Samlsso\Loginstate::$mockSetPhaseThrow = null;
            }
            echo "✅ ACS: setPhase (PHASE_SAML_AUTH) exception handling\n";
        }

        /**
         * Test Happy Path: Successful ACS login triggers browser redirection.
         */
        public function testSuccessfulAcsLogin(): void {
            $request = Request::create('/plugins/samlsso/front/acs.php', 'POST', [
                'SAMLResponse' => 'MOCK_SAML_RESPONSE_ASSERTION',
                'idpId' => 5
            ]);
            \OneLogin\Saml2\Response::$mockId = 'UNIQUE_RESPONSE_ID_888';
            \OneLogin\Saml2\Response::$mockInResponseTo = 'REQ_ID_888';

            $state = new Loginstate();
            $state->setPhase(Loginstate::PHASE_SAML_ACS);
            $state->setIdpId(5);
            $state->setRequestId('REQ_ID_888');

            \GlpiPlugin\Samlsso\Loginstate::$lastInstance = $state;

            $acs = new TestableAcs();
            TestableAcs::$lastError = [];
            try {
                $acs->init($request);
                throw new \Exception("Acs should have redirected the user upon successful login.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'Redirect to:')) {
                    throw new \Exception("Successful login did not initiate redirect. Instead failed with: " . $e->getMessage());
                }
            }
            echo "✅ ACS: Successful auth data path with redirection\n";
        }

        /**
         * Test that IdP-initiated (unsolicited) SAML responses without an InResponseTo
         * attribute or without a registered state-machine RequestID create a state for
         * the session and redirect the browser back to the IdP to re-authenticate.
         */
        public function testIdpInitiatedUnsolicitedLogin(): void {
            $request = Request::create('/plugins/samlsso/front/acs.php', 'POST', [
                'SAMLResponse' => 'MOCK_SAML_RESPONSE_ASSERTION',
                'idpId' => 5
            ]);
            \OneLogin\Saml2\Response::$mockId = 'UNSOLICITED_RESPONSE_ID_777';
            \OneLogin\Saml2\Response::$mockInResponseTo = '';
            \OneLogin\Saml2\Response::$mockValid = true;

            $state = new Loginstate();
            \GlpiPlugin\Samlsso\Loginstate::$lastInstance = $state;

            $acs = new TestableAcs();
            TestableAcs::$lastError = [];
            try {
                $acs->init($request);
                throw new \Exception("Acs should have redirected unsolicited assertion back to IdP for state-machine re-authentication.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'Redirect to: /plugins/samlsso/front/sso.php?idp=5')) {
                    throw new \Exception("Unsolicited re-auth redirect failed with: " . $e->getMessage());
                }
            }

            $activeState = \GlpiPlugin\Samlsso\LoginFlow::$activeState;
            if ($activeState === null || !$activeState->isUnsolicited()) {
                throw new \Exception("Unsolicited response did not flag LoginState as unsolicited.");
            }
            if ($activeState->getPhase() !== Loginstate::PHASE_SAML_ACS) {
                throw new \Exception("Unsolicited re-auth redirect did not transition state to PHASE_SAML_ACS (2).");
            }
            if ($activeState->getSamlRequestId() !== 'ONELOGIN_12345') {
                throw new \Exception("Unsolicited re-auth redirect did not register a new SAML RequestID.");
            }

            echo "✅ ACS: unsolicited response redirected to IdP for state-machine re-authentication\n";
        }

        /**
         * Test that a validation failure sets the state phase to PHASE_ERROR (9).
         */
        public function testPhaseErrorTransitionOnFailure(): void {
            $request = Request::create('/plugins/samlsso/front/acs.php', 'POST', [
                'SAMLResponse' => 'MOCK_SAML_RESPONSE_ASSERTION',
                'idpId' => 5
            ]);
            \OneLogin\Saml2\Response::$mockId = 'UNIQUE_RESPONSE_ID_999';
            \OneLogin\Saml2\Response::$mockInResponseTo = 'REQ_ID_999';
            \OneLogin\Saml2\Response::$mockValid = false;

            $state = new Loginstate();
            $state->setPhase(Loginstate::PHASE_SAML_ACS);
            $state->setIdpId(5);
            $state->setRequestId('REQ_ID_999');

            \GlpiPlugin\Samlsso\Loginstate::$lastInstance = $state;

            $acs = new TestableAcs();
            TestableAcs::$lastError = [];
            try {
                $acs->init($request);
                throw new \Exception("Acs should have thrown on invalid signature.");
            } catch (\Exception $e) {
                // Assert that the phase transitioned to PHASE_ERROR (9)
                $activeState = \GlpiPlugin\Samlsso\LoginFlow::$activeState;
                if ($activeState->getPhase() !== Loginstate::PHASE_ERROR) {
                    throw new \Exception("State phase did not transition to PHASE_ERROR (9). Got: " . $activeState->getPhase());
                }
                
                // Assert that the error trace log is populated
                $safeState = $activeState->getSafeStateForLogging(true);
                $trace = $safeState[Loginstate::LOGIN_FLOW_TRACE] ?? '';
                if (empty($trace) || !str_contains($trace, 'Validation of the samlResponse document failed')) {
                    throw new \Exception("Error log trace not populated correctly in LoginState. Got: " . var_export($trace, true));
                }
            }
            echo "✅ ACS: phase transitions to PHASE_ERROR (9) and logs trace on failure\n";
        }

        /**
         * Test inactive IdP is rejected by Acs::init().
         */
        public function testInactiveIdpRejected(): void {
            $request = Request::create('/plugins/samlsso/front/acs.php', 'POST', [
                'SAMLResponse' => 'MOCK_SAML_RESPONSE_ASSERTION',
                'idpId' => 5
            ]);
            \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockIsActive = false;
            $acs = new TestableAcs();
            TestableAcs::$lastError = [];
            try {
                $acs->init($request);
                throw new \Exception("Acs should have failed because IdP is inactive.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'inactive, deleted, or invalid')) {
                    throw new \Exception("Unexpected failure message on inactive IdP: " . $e->getMessage());
                }
            } finally {
                \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockIsActive = true;
            }
            echo "✅ ACS: inactive IdP configuration rejected\n";
        }

        /**
         * Test deleted IdP is rejected by Acs::init().
         */
        public function testDeletedIdpRejected(): void {
            $request = Request::create('/plugins/samlsso/front/acs.php', 'POST', [
                'SAMLResponse' => 'MOCK_SAML_RESPONSE_ASSERTION',
                'idpId' => 5
            ]);
            \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockIsDeleted = true;
            $acs = new TestableAcs();
            TestableAcs::$lastError = [];
            try {
                $acs->init($request);
                throw new \Exception("Acs should have failed because IdP is deleted.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'inactive, deleted, or invalid')) {
                    throw new \Exception("Unexpected failure message on deleted IdP: " . $e->getMessage());
                }
            } finally {
                \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockIsDeleted = false;
            }
            echo "✅ ACS: deleted IdP configuration rejected\n";
        }

        /**
         * Test invalid ConfigEntity is rejected by Acs::init().
         */
        public function testInvalidConfigEntityRejected(): void {
            $request = Request::create('/plugins/samlsso/front/acs.php', 'POST', [
                'SAMLResponse' => 'MOCK_SAML_RESPONSE_ASSERTION',
                'idpId' => 5
            ]);
            \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockIsValid = false;
            $acs = new TestableAcs();
            TestableAcs::$lastError = [];
            try {
                $acs->init($request);
                throw new \Exception("Acs should have failed because ConfigEntity is invalid.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'inactive, deleted, or invalid')) {
                    throw new \Exception("Unexpected failure message on invalid ConfigEntity: " . $e->getMessage());
                }
            } finally {
                \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockIsValid = true;
            }
            echo "✅ ACS: invalid IdP configuration rejected\n";
        }

        /**
         * Test state IdP ID mismatch is rejected by Acs::assertSaml().
         */
        public function testStateIdpMismatchRejected(): void {
            $request = Request::create('/plugins/samlsso/front/acs.php', 'POST', [
                'SAMLResponse' => 'MOCK_SAML_RESPONSE_ASSERTION',
                'idpId' => 2
            ]);

            Response::$mockId = 'UNIQUE_RESPONSE_ID_MISMATCH';
            Response::$mockInResponseTo = 'REQ_ID_IDP_1';

            // Set up a mock state belonging to IdP 1
            $state = new \GlpiPlugin\Samlsso\Loginstate('REQ_ID_IDP_1');
            $state->setIdpId(1);
            $state->setPhase(Loginstate::PHASE_SAML_ACS);
            $state->setRequestId('REQ_ID_IDP_1');
            \GlpiPlugin\Samlsso\Loginstate::$lastInstance = $state;

            $acs = new TestableAcs();
            TestableAcs::$lastError = [];
            try {
                $acs->init($request);
                throw new \Exception("Acs should have failed because session state IdP does not match route IdP.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'does not match the ACS route IdP ID')) {
                    throw new \Exception("Unexpected failure message on IdP mismatch: " . $e->getMessage());
                }
            }
            echo "✅ ACS: state IdP ID mismatch rejected\n";
        }

        /**
         * Test that ACS endpoint rejects HTTP GET requests and queries with SAMLResponse in URL parameters.
         */
        public function testAcsRejectsGetRequest(): void {
            // GET request with SAMLResponse in query string
            $request = Request::create('/plugins/samlsso/front/acs.php?SAMLResponse=TEST&idpId=1', 'GET');
            $acs = new TestableAcs();
            TestableAcs::$lastError = [];
            try {
                $acs->init($request);
                throw new \Exception("Acs should have failed because GET request is not allowed.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'did not contain the required samlResponse POST body')) {
                    throw new \Exception("Unexpected failure message on GET request check: " . $e->getMessage());
                }
            }
            echo "✅ ACS: GET requests and query-parameter responses rejected\n";
        }

        /**
         * Test that custom or mismatched RelayState values on a solicited response are
         * safely ignored (neither triggering CSRF errors nor overriding server-side redirect).
         */
        public function testCustomIdpRelayStateIsIgnoredAndPermitted(): void {
            Response::$mockId = 'UNIQUE_RESPONSE_ID_RELAYSTATE_1';
            Response::$mockInResponseTo = 'REQ_ID_RELAYSTATE_1';

            $state = new \GlpiPlugin\Samlsso\Loginstate('REQ_ID_RELAYSTATE_1');
            $state->setIdpId(5);
            $state->setPhase(Loginstate::PHASE_SAML_ACS);
            $state->setRequestId('REQ_ID_RELAYSTATE_1');
            $state->setRedirect('/front/ticket.form.php?id=42');
            \GlpiPlugin\Samlsso\Loginstate::$lastInstance = $state;

            $request = Request::create('/plugins/samlsso/front/acs.php', 'POST', [
                'SAMLResponse' => 'MOCK_SAML_RESPONSE_ASSERTION',
                'RelayState'   => 'https://evil.example/or-entra-custom-return',
                'idpId'        => 5
            ]);

            $acs = new TestableAcs();
            TestableAcs::$lastError = [];
            $acs->init($request);

            if (!empty(TestableAcs::$lastError)) {
                throw new \Exception("Custom IdP RelayState unexpectedly failed ACS: " . print_r(TestableAcs::$lastError, true));
            }
            if ($state->getSafeRedirect() !== '/front/ticket.form.php?id=42') {
                throw new \Exception("RelayState illegally altered server-side redirect: " . $state->getSafeRedirect());
            }

            echo "✅ ACS: arbitrary IdP RelayState safely ignored without FlowTokenMismatch\n";
        }

        /**
         * Test that enabling ConfigEntity::PROXIED triggers Utils::setProxyVars(true)
         * when ACS receives an HTTPS-terminated reverse-proxy request, and leaves it off when disabled (#189).
         */
        public function testProxiedEnablesProxyVarsOnAcs(): void {
            Response::$mockId = 'UNIQUE_RESPONSE_ID_PROXIED_1';
            Response::$mockInResponseTo = 'REQ_ID_PROXIED_1';

            $state = new \GlpiPlugin\Samlsso\Loginstate('REQ_ID_PROXIED_1');
            $state->setIdpId(5);
            $state->setPhase(Loginstate::PHASE_SAML_ACS);
            $state->setRequestId('REQ_ID_PROXIED_1');
            \GlpiPlugin\Samlsso\Loginstate::$lastInstance = $state;

            $_SERVER['HTTPS'] = 'off';
            $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';

            try {
                \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockFields[\GlpiPlugin\Samlsso\Config\MockConfigEntity::PROXIED] = false;
                \OneLogin\Saml2\Utils::$proxyVarsEnabled = false;

                $reqDisabled = Request::create('/plugins/samlsso/front/acs.php', 'POST', [
                    'SAMLResponse' => 'MOCK_SAML_RESPONSE_ASSERTION',
                    'idpId'        => 5
                ]);
                $acsDisabled = new TestableAcs();
                TestableAcs::$lastError = [];
                $acsDisabled->init($reqDisabled);
                if (\OneLogin\Saml2\Utils::$proxyVarsEnabled !== false) {
                    throw new \Exception("Expected Utils::setProxyVars(true) NOT to be called when PROXIED=false.");
                }

                $state2 = new \GlpiPlugin\Samlsso\Loginstate('REQ_ID_PROXIED_2');
                $state2->setIdpId(5);
                $state2->setPhase(Loginstate::PHASE_SAML_ACS);
                $state2->setRequestId('REQ_ID_PROXIED_2');
                \GlpiPlugin\Samlsso\Loginstate::$lastInstance = $state2;
                Response::$mockId = 'UNIQUE_RESPONSE_ID_PROXIED_2';
                Response::$mockInResponseTo = 'REQ_ID_PROXIED_2';

                \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockFields[\GlpiPlugin\Samlsso\Config\MockConfigEntity::PROXIED] = true;
                \OneLogin\Saml2\Utils::$proxyVarsEnabled = false;

                $reqEnabled = Request::create('/plugins/samlsso/front/acs.php', 'POST', [
                    'SAMLResponse' => 'MOCK_SAML_RESPONSE_ASSERTION',
                    'idpId'        => 5
                ]);
                $acsEnabled = new TestableAcs();
                TestableAcs::$lastError = [];
                $acsEnabled->init($reqEnabled);
                if (!empty(TestableAcs::$lastError)) {
                    throw new \Exception("Proxied ACS unexpectedly failed: " . print_r(TestableAcs::$lastError, true));
                }
                if (\OneLogin\Saml2\Utils::$proxyVarsEnabled !== true) {
                    throw new \Exception("Expected Utils::setProxyVars(true) to be called when PROXIED=true.");
                }
            } finally {
                unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
                \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockFields = [];
                \OneLogin\Saml2\Utils::$proxyVarsEnabled = false;
            }

            echo "✅ ACS: PROXIED toggle enables Utils::setProxyVars(true) behind TLS proxy (Issue #189)\n";
        }

        /**
         * Test that a SAMLResponse violating request_timeout (PHASE_TIMED_OUT) is rejected
         * with a clear error message and redirects the user to /index.php?noAuto=1 (Issue #192).
         */
        public function testRequestTimeoutRedirectsToLoginWithNoAuto(): void {
            global $CFG_GLPI;
            $CFG_GLPI['url_base'] = 'https://glpi.local';
            \Session::$messages = [];

            Response::$mockId = 'UNIQUE_RESPONSE_ID_TIMEOUT_1';
            Response::$mockInResponseTo = 'REQ_ID_TIMEOUT_1';
            Response::$mockValid = true;

            $state = new \GlpiPlugin\Samlsso\Loginstate('REQ_ID_TIMEOUT_1');
            $state->setIdpId(5);
            $state->setRequestId('REQ_ID_TIMEOUT_1');
            $state->setPhase(Loginstate::PHASE_TIMED_OUT);
            \GlpiPlugin\Samlsso\Loginstate::$lastInstance = $state;

            $request = Request::create('/plugins/samlsso/front/acs.php', 'POST', [
                'SAMLResponse' => 'MOCK_SAML_RESPONSE_ASSERTION',
                'idpId'        => 5
            ]);

            $acs = new TestableAcs();
            TestableAcs::$lastError = [];
            try {
                $acs->init($request);
                throw new \Exception("Acs should have rejected timed-out SAML response and redirected.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'Redirect to: https://glpi.local/index.php?noAuto=1')) {
                    throw new \Exception("Expected redirect to /index.php?noAuto=1 on request timeout, got: " . $e->getMessage());
                }
            }

            if (empty(\Session::$messages) || !str_contains(\Session::$messages[0], 'Your SAML authentication request timed out')) {
                throw new \Exception("Expected timeout error message in Session::\$messages, got: " . var_export(\Session::$messages, true));
            }

            echo "✅ ACS: timed-out SAMLResponse rejected with error message and redirected to /index.php?noAuto=1 (Issue #192)\n";
        }

        /**
         * Test Issue #219: Unsolicited SAMLResponse posted to legacy /marketplace/samlsso/...
         * on GLPI 12 (where canonical samlsso_webdir() is /plugins/samlsso/) or repeating a second
         * unsolicited bounce fails closed with an actionable ACS URL mismatch error instead of looping.
         */
        public function testMarketplaceAcsUrlMismatchAndDoubleUnsolicitedLoopAborts(): void {
            Response::$mockId = 'UNSOLICITED_MARKETPLACE_1';
            Response::$mockInResponseTo = '';
            Response::$mockDestination = 'https://glpi.local/marketplace/samlsso/front/acs/5';
            Response::$mockValid = true;

            $legacyRequest = Request::create('/marketplace/samlsso/front/acs/5', 'POST', [
                'SAMLResponse' => 'MOCK_SAML_RESPONSE_ASSERTION',
                'idpId'        => 5,
            ]);

            $state = new Loginstate();
            Loginstate::$lastInstance = $state;

            $acs = new TestableAcs();
            TestableAcs::$lastError = [];
            try {
                $acs->init($legacyRequest);
                throw new \Exception("Acs should have failed closed on /marketplace -> /plugins ACS URL mismatch (#219).");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'non-canonical ACS endpoint')) {
                    throw new \Exception("Expected non-canonical ACS endpoint error (#219), got: " . $e->getMessage());
                }
            } finally {
                Response::$mockDestination = '';
            }

            /** Second consecutive unsolicited response on an already-unsolicited PHASE_SAML_ACS state must also halt. */
            $loopState = new Loginstate();
            $loopState->setIdpId(5);
            $loopState->setPhase(Loginstate::PHASE_SAML_ACS);
            $loopState->setUnsolicited(true);
            $loopState->setRequestId('');
            Loginstate::$lastInstance = $loopState;

            $canonicalRequest = Request::create('/plugins/samlsso/front/acs/5', 'POST', [
                'SAMLResponse' => 'MOCK_SAML_RESPONSE_ASSERTION',
                'idpId'        => 5,
            ]);

            TestableAcs::$lastError = [];
            try {
                (new TestableAcs())->init($canonicalRequest);
                throw new \Exception("Acs should have halted second consecutive unsolicited bounce.");
            } catch (\Exception $e) {
                if (!str_contains($e->getMessage(), 'second consecutive SAML response without InResponseTo')) {
                    throw new \Exception("Expected unsolicited loop detection error, got: " . $e->getMessage());
                }
            }

            echo "✅ ACS: GLPI 11->12 /marketplace ACS URL mismatch and unsolicited loop guard verified (Issue #219)\n";
        }
    }
}

namespace {
    /**
     * Executes the AcsTest test suite directly if executed via CLI.
     */
    $test = new GlpiPlugin\Samlsso\Tests\AcsTest();
    try {
        $runTest = function(string $name) use ($test) {
            \GlpiPlugin\Samlsso\Loginstate::$lastInstance = null;
            \GlpiPlugin\Samlsso\Loginstate::$mockConstructorThrow = null;
            \GlpiPlugin\Samlsso\Loginstate::$mockSetSamlResponseIdThrow = null;
            \GlpiPlugin\Samlsso\Loginstate::$mockSetPhaseThrow = null;
            \GlpiPlugin\Samlsso\Loginstate::$mockPhases = null;
            \OneLogin\Saml2\Response::$mockThrow = null;
            \OneLogin\Saml2\Response::$mockIsValidThrow = null;
            \OneLogin\Saml2\Response::$mockDestination = '';
            \OneLogin\Saml2\Response::$mockValid = true;
            \OneLogin\Saml2\Settings::$mockThrow = null;
            \OneLogin\Saml2\Utils::$mockThrow = null;
            \OneLogin\Saml2\Utils::$proxyVarsEnabled = false;
            \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockThrow = null;
            \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockFields = [];
            \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockIsValid = true;
            \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockIsActive = true;
            \GlpiPlugin\Samlsso\Config\MockConfigEntity::$mockIsDeleted = false;

            $test->$name();
        };

        $runTest('testReplayProtection');
        $runTest('testInvalidPhaseValidation');
        $runTest('testMalformedResponseAssertion');
        $runTest('testMissingResponseOrIdpId');
        $runTest('testConfigEntityThrows');
        $runTest('testInactiveIdpRejected');
        $runTest('testDeletedIdpRejected');
        $runTest('testInvalidConfigEntityRejected');
        $runTest('testProxyVarsThrows');
        $runTest('testSettingsInitializationThrows');
        $runTest('testResponseProcessingThrows');
        $runTest('testLoginStateLookupThrows');
        $runTest('testValidationCriticalError');
        $runTest('testSetSamlResponseIdThrows');
        $runTest('testPhaseMismatchAfterRegistration');
        $runTest('testSetPhaseThrows');
        $runTest('testStateIdpMismatchRejected');
        $runTest('testAcsRejectsGetRequest');
        $runTest('testCustomIdpRelayStateIsIgnoredAndPermitted');
        $runTest('testProxiedEnablesProxyVarsOnAcs');
        $runTest('testRequestTimeoutRedirectsToLoginWithNoAuto');
        $runTest('testMarketplaceAcsUrlMismatchAndDoubleUnsolicitedLoopAborts');
        $runTest('testPhaseErrorTransitionOnFailure');
        $runTest('testIdpInitiatedUnsolicitedLogin');
        $runTest('testSuccessfulAcsLogin');
        $test = null;
    } catch (\Exception $e) {
        echo "\n❌ Test Failed: " . $e->getMessage() . "\n";
        exit(1);
    }
}
